<?php
/**
 * 简易后台：直播间点数范围 & 指定用户点数管理
 *
 * 部署位置：网站根目录 /admin.php
 *
 * 使用步骤：
 * 1. 打开 https://你的域名/admin.php
 * 2. 第一步输入「直播间房间号或链接」，系统会解析出 room_id，并确保存在对应目录：
 *      /{room_id}/rolldian.txt
 *      /{room_id}/yonghu.txt
 *      /{room_id}/dalao.txt
 * 3. 在同一页面上：
 *      - 可以查看/修改当前 roll 范围（rolldian.txt，格式：1----8800）
 *      - 可以从 yonghu.txt 下拉选择用户，或手动输入用户名 + 点数，写入 dalao.txt
 */

declare(strict_types=1);

//-------------------- 通用工具 --------------------//

/**
 * 解析直播间输入：
 * - 纯数字：视为 room_id
 * - 链接：https://live.douyin.com/504448096643 解析 path 中的数字
 */
function parse_room_input(string $raw): array
{
    $raw = trim($raw);
    if ($raw === '') {
        return [false, '请输入直播间房间号或完整链接'];
    }

    // 纯数字
    if (preg_match('/^\d{3,30}$/', $raw)) {
        return [$raw, ''];
    }

    // 尝试当作 URL 解析
    if (!preg_match('#^https?://#i', $raw)) {
        $raw = 'https://' . $raw;
    }
    $parts = @parse_url($raw);
    if (!$parts || empty($parts['path'])) {
        return [false, '无法解析链接，请输入类似 https://live.douyin.com/123456 的地址'];
    }
    $path = trim($parts['path'], '/');
    if (!preg_match('/^(\d{3,30})$/', $path, $m)) {
        return [false, '链接中的路径不是有效的房间号，请检查'];
    }
    return [$m[1], ''];
}

/**
 * 直播间目录，例如 /www/wwwroot/站点/504448096643/
 */
function room_dir(string $roomId): string
{
    return rtrim(__DIR__, DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR . $roomId . DIRECTORY_SEPARATOR;
}

function ensure_dir(string $dir): void
{
    if (!is_dir($dir)) {
        mkdir($dir, 0755, true);
    }
}

function safe_read(string $file): string
{
    if (!is_file($file)) {
        return '';
    }
    $data = @file_get_contents($file);
    return $data === false ? '' : $data;
}

function safe_write(string $file, string $content, bool $append = false): void
{
    $mode = $append ? 'ab' : 'wb';
    $fp   = @fopen($file, $mode);
    if ($fp === false) {
        return;
    }
    if (flock($fp, LOCK_EX)) {
        fwrite($fp, $content);
        fflush($fp);
        flock($fp, LOCK_UN);
    }
    fclose($fp);
}

//-------------------- 处理表单 --------------------//

$step        = 'input_room';
$roomInput   = '';
$roomId      = '';
$msg         = '';
$error       = '';
$rangeMin    = 1;
$rangeMax    = 8800;
// 支持最多 3 个大佬配置
$dalaoUsers  = ['', '', ''];
$dalaoPoints = ['', '', ''];

if (isset($_POST['step']) && $_POST['step'] === 'config_room') {
    // 已经提交了房间号 / 链接
    $roomInput = (string)($_POST['room_input'] ?? '');
    [$parsed, $err] = parse_room_input($roomInput);
    if ($parsed === false) {
        $error = $err;
        $step  = 'input_room';
    } else {
        $roomId = $parsed;
        $step   = 'config_room';
    }
} elseif (isset($_POST['step']) && $_POST['step'] === 'save_config') {
    // 保存点数范围或大佬配置
    $roomId = (string)($_POST['room_id'] ?? '');
    if (!preg_match('/^\d{3,30}$/', $roomId)) {
        $error = 'room_id 无效，请重新输入';
        $step  = 'input_room';
    } else {
        $step = 'config_room';

        // 处理点数范围保存
        if (isset($_POST['save_range'])) {
            $min = (int)($_POST['range_min'] ?? 1);
            $max = (int)($_POST['range_max'] ?? 8800);
            if ($min <= 0 || $max < $min) {
                $error = '点数范围不合法，请检查最小值和最大值';
            } else {
                $dir  = room_dir($roomId);
                ensure_dir($dir);
                $file = $dir . 'rolldian.txt';
                $raw  = $min . '----' . $max;
                safe_write($file, $raw . "\n", false);
                $msg = '点数范围已保存：' . $raw;
            }
        }

        // 处理大佬配置保存（支持最多 3 个用户名 + 点数）
        if (isset($_POST['save_dalao'])) {
            $entries = [];
            for ($i = 1; $i <= 3; $i++) {
                $u = trim((string)($_POST["dalao_user_{$i}"] ?? ''));
                $p = trim((string)($_POST["dalao_points_{$i}"] ?? ''));
                $dalaoUsers[$i - 1]  = $u;
                $dalaoPoints[$i - 1] = $p;
                $pv = (int)$p;
                if ($u !== '' && $pv > 0) {
                    $entries[] = $u . '----' . $pv;
                }
            }

            if (empty($entries)) {
                $error = '请至少输入一行有效的大佬用户名和点数';
            } else {
                $dir  = room_dir($roomId);
                ensure_dir($dir);
                $file = $dir . 'dalao.txt';
                safe_write($file, implode("\n", $entries) . "\n", false);
                $msg = '已保存大佬配置，共 ' . count($entries) . ' 条。';
            }
        }
    }
}

// 如果当前步骤是配置阶段，需要加载当前房间的 rolldian / yonghu / dalao
if ($step === 'config_room' && $roomId !== '') {
    $dir = room_dir($roomId);
    ensure_dir($dir);

    // 读取当前点数范围
    $rolldianFile = $dir . 'rolldian.txt';
    $raw          = trim(safe_read($rolldianFile));
    if ($raw === '') {
        $raw = '1----8800';
        safe_write($rolldianFile, $raw . "\n", false);
    }
    if (strpos($raw, '----') !== false) {
        [$a, $b] = explode('----', $raw, 2);
        $a = (int)$a;
        $b = (int)$b;
        if ($a > 0 && $b >= $a) {
            $rangeMin = $a;
            $rangeMax = $b;
        }
    }

    // 读取当前大佬配置（最多 3 条）
    $dalaoFile = $dir . 'dalao.txt';
    $dalaoRaw  = trim(safe_read($dalaoFile));
    if ($dalaoRaw !== '') {
        $lines = preg_split('/\r\n|\r|\n/', $dalaoRaw);
        $idx   = 0;
        foreach ($lines as $line) {
            $line = trim($line);
            if ($line === '' || strpos($line, '----') === false) {
                continue;
            }
            [$u, $v] = explode('----', $line, 2);
            $u = trim($u);
            $v = trim($v);
            if ($u === '' || $v === '') {
                continue;
            }
            $dalaoUsers[$idx]  = $u;
            $dalaoPoints[$idx] = $v;
            $idx++;
            if ($idx >= 3) {
                break;
            }
        }
    }

    // 确保 yonghu.txt 存在（供 roll.py 使用），但这里不再生成下拉列表
    $yonghuFile = $dir . 'yonghu.txt';
    if (!is_file($yonghuFile)) {
        safe_write($yonghuFile, "", false);
    }
}

//-------------------- 输出 HTML --------------------//

?>
<!doctype html>
<html lang="zh-CN">
<head>
    <meta charset="utf-8">
    <title>直播间点数后台管理</title>
    <style>
        body {
            margin: 0;
            font-family: -apple-system, BlinkMacSystemFont, "Segoe UI", "Microsoft YaHei", sans-serif;
            background: #111827;
            color: #e5e7eb;
        }
        .container {
            max-width: 900px;
            margin: 24px auto;
            padding: 0 16px;
        }
        .card {
            background: #1f2937;
            border: 1px solid #374151;
            border-radius: 8px;
            padding: 16px 20px;
            margin-bottom: 16px;
        }
        h1, h2 {
            margin: 0 0 12px;
            font-weight: 600;
        }
        label {
            display: inline-block;
            margin: 6px 0;
        }
        input[type="text"], select, input[type="number"] {
            background: #111827;
            border: 1px solid #4b5563;
            border-radius: 4px;
            padding: 4px 8px;
            color: #e5e7eb;
        }
        input[type="text"]:focus,
        select:focus,
        input[type="number"]:focus {
            outline: none;
            border-color: #3b82f6;
        }
        .btn {
            display: inline-block;
            padding: 6px 16px;
            border-radius: 4px;
            border: none;
            background: #1f6feb;
            color: #fff;
            cursor: pointer;
            font-weight: 500;
            margin-top: 8px;
        }
        .btn:hover {
            background: #388bfd;
        }
        .msg {
            padding: 8px 12px;
            border-radius: 4px;
            margin-bottom: 12px;
            font-size: 13px;
        }
        .msg.ok {
            background: #065f46;
            border: 1px solid #10b981;
        }
        .msg.err {
            background: #7f1d1d;
            border: 1px solid #f87171;
        }
        .row {
            margin-bottom: 8px;
        }
        small {
            color: #9ca3af;
        }
    </style>
</head>
<body>
<div class="container">

    <h1>直播间点数后台管理</h1>

    <?php if ($msg !== ''): ?>
        <div class="msg ok"><?php echo htmlspecialchars($msg, ENT_QUOTES, 'UTF-8'); ?></div>
    <?php endif; ?>

    <?php if ($error !== ''): ?>
        <div class="msg err"><?php echo htmlspecialchars($error, ENT_QUOTES, 'UTF-8'); ?></div>
    <?php endif; ?>

    <?php if ($step === 'input_room'): ?>
        <div class="card">
            <h2>1. 选择直播间</h2>
            <form method="post">
                <input type="hidden" name="step" value="config_room">
                <div class="row">
                    <label>
                        直播间房间号 / 链接：
                        <input type="text" name="room_input" style="width: 320px;"
                               value="<?php echo htmlspecialchars($roomInput, ENT_QUOTES, 'UTF-8'); ?>">
                    </label>
                </div>
                <div class="row">
                    <small>示例：504448096643 或 https://live.douyin.com/504448096643</small>
                </div>
                <button type="submit" class="btn">下一步</button>
            </form>
        </div>

    <?php elseif ($step === 'config_room'): ?>

        <div class="card">
            <h2>当前直播间：<?php echo htmlspecialchars($roomId, ENT_QUOTES, 'UTF-8'); ?></h2>
            <form method="post">
                <input type="hidden" name="step" value="save_config">
                <input type="hidden" name="room_id" value="<?php echo htmlspecialchars($roomId, ENT_QUOTES, 'UTF-8'); ?>">

                <div class="row">
                    <strong>点数范围（rolldian.txt）：</strong><br>
                    <label>最小值：
                        <input type="number" name="range_min" value="<?php echo (int)$rangeMin; ?>" style="width: 100px;">
                    </label>
                    <label style="margin-left: 12px;">最大值：
                        <input type="number" name="range_max" value="<?php echo (int)$rangeMax; ?>" style="width: 100px;">
                    </label>
                    <div class="row">
                        <small>格式将保存为：min----max，例如 1----8800</small>
                    </div>
                    <button type="submit" name="save_range" value="1" class="btn">保存点数范围</button>
                </div>

                <hr style="margin: 16px 0; border-color: #374151;">

                <div class="row">
                    <strong>指定用户点数（dalao.txt，最多 3 条）：</strong><br>
                    <?php for ($i = 1; $i <= 3; $i++): ?>
                        <div class="row">
                            <label>用户名<?php echo $i; ?>：
                                <input type="text" name="dalao_user_<?php echo $i; ?>" style="width: 200px;"
                                       value="<?php echo htmlspecialchars($dalaoUsers[$i-1] ?? '', ENT_QUOTES, 'UTF-8'); ?>">
                            </label>
                            <label style="margin-left: 12px;">点数：
                                <input type="number" name="dalao_points_<?php echo $i; ?>" style="width: 120px;"
                                       value="<?php echo htmlspecialchars($dalaoPoints[$i-1] ?? '', ENT_QUOTES, 'UTF-8'); ?>">
                            </label>
                        </div>
                    <?php endfor; ?>
                    <div class="row">
                        <small>说明：每行代表一位大佬。roll.py 会在该用户下一次 roll 时优先使用对应点数，并通过 clear_dalao 按用户名清除已使用的配置。</small>
                    </div>
                    <button type="submit" name="save_dalao" value="1" class="btn">保存大佬点数</button>
                </div>
            </form>
        </div>

        <div class="card">
            <a href="admin.php" class="btn" style="text-decoration:none;">切换其它直播间</a>
        </div>

    <?php endif; ?>

</div>
</body>
</html>


