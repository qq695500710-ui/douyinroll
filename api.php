<?php
/**
 * 通用 API 入口：用于 roll.py 与服务器之间的数据交互
 *
 * 部署位置：网站根目录 /api.php
 * 根目录结构示例：
 *   /www/wwwroot/2700-500.your-site.example.com/
 *     ├─ api.php
 *     ├─ 504448096643/
 *     │    ├─ rolldian.txt   # 例如：1----8800
 *     │    ├─ yonghu.txt     # 每行一个用户名
 *     │    └─ dalao.txt      # 例如：流川枫----98575
 *     └─ 其它文件...
 *
 * 支持的操作（通过 ?op=xxx 选择）：
 *
 * 1) 初始化直播间目录：
 *    GET/POST  op=init_room&room_id=504448096643
 *
 * 2) 追加用户名到 yonghu.txt（去重）：
 *    POST op=append_user&room_id=504448096643&username=真红
 *
 * 3) 获取 roll 范围（解析 rolldian.txt）：
 *    GET op=get_roll_range&room_id=504448096643
 *    返回 {min,max,raw}
 *
 * 4) 设置 roll 范围（可选，后台使用）：
 *    POST op=set_roll_range&room_id=504448096643&min=1&max=8800
 *
 * 5) 获取 dalao 配置（只读取，不清空）：
 *    GET op=get_dalao&room_id=504448096643
 *    返回 data = {room_id, list:[{username,fixed_roll}, ...]}，支持多条记录
 *
 * 6) 设置 dalao 配置（可选，后台使用）：
 *    POST op=set_dalao&room_id=504448096643&username=流川枫&fixed_roll=98575
 *
 * 7) 清理 dalao.txt 中的记录：
 *    - 清理指定用户：POST op=clear_dalao&room_id=504448096643&username=流川枫
 *    - 若未传 username，则清空整个文件
 *
 * 所有返回统一为 JSON：
 *   { "ok": true/false, "data": ..., "error": "错误信息" }
 */

declare(strict_types=1);

header('Content-Type: application/json; charset=utf-8');

//==================== 通用工具函数 ====================//

/**
 * 输出 JSON 并结束脚本
 */
function json_response(bool $ok, $data = null, string $error = ''): void
{
    echo json_encode(
        [
            'ok'    => $ok,
            'data'  => $data,
            'error' => $error,
        ],
        JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES
    );
    exit;
}

/**
 * 如需鉴权，可在此处增加 token 校验
 */
function check_auth(): void
{
    // 示例（如需启用，取消下列注释）：
    // $token  = $_REQUEST['token'] ?? '';
    // $secret = 'YOUR_SECRET_TOKEN';
    // if ($token !== $secret) {
    //     json_response(false, null, 'invalid token');
    // }
}

/**
 * 获取并校验 room_id：仅允许 3~30 位数字，防止目录穿越
 */
function require_room_id(): string
{
    $roomId = trim((string)($_REQUEST['room_id'] ?? ''));
    if ($roomId === '' || !preg_match('/^\d{3,30}$/', $roomId)) {
        json_response(false, null, 'room_id 无效，只能是 3~30 位数字');
    }
    return $roomId;
}

/**
 * 返回某个直播间目录的物理路径，例如 /var/www/html/504448096643/
 */
function room_dir(string $roomId): string
{
    return rtrim(__DIR__, DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR . $roomId . DIRECTORY_SEPARATOR;
}

/**
 * 确保目录存在
 */
function ensure_dir(string $dir): void
{
    if (!is_dir($dir)) {
        if (!mkdir($dir, 0755, true) && !is_dir($dir)) {
            json_response(false, null, '无法创建目录：' . $dir);
        }
    }
}

/**
 * 安全写文件（带简单 flock）
 *
 * @param string $file   文件完整路径
 * @param string $content 写入内容
 * @param bool   $append 是否追加写入
 */
function safe_write(string $file, string $content, bool $append = false): void
{
    $mode = $append ? 'ab' : 'wb';
    $fp   = @fopen($file, $mode);
    if ($fp === false) {
        json_response(false, null, '无法写入文件：' . basename($file));
    }
    if (flock($fp, LOCK_EX)) {
        fwrite($fp, $content);
        fflush($fp);
        flock($fp, LOCK_UN);
    }
    fclose($fp);
}

/**
 * 读取文件内容（不存在返回空字符串）
 */
function safe_read(string $file): string
{
    if (!is_file($file)) {
        return '';
    }
    $data = @file_get_contents($file);
    return $data === false ? '' : $data;
}

//==================== 业务逻辑 ====================//

check_auth();

$op = $_REQUEST['op'] ?? '';

switch ($op) {
    // 1. 初始化直播间目录
    case 'init_room':
        $roomId = require_room_id();
        $dir    = room_dir($roomId);
        ensure_dir($dir);

        $rolldian = $dir . 'rolldian.txt';
        $yonghu   = $dir . 'yonghu.txt';
        $dalao    = $dir . 'dalao.txt';

        if (!is_file($rolldian)) {
            // 默认 roll 范围 1~8000
            safe_write($rolldian, "1----8000\n", false);
        }
        if (!is_file($yonghu)) {
            safe_write($yonghu, "", false);
        }
        if (!is_file($dalao)) {
            safe_write($dalao, "", false);
        }

        $host = $_SERVER['HTTP_HOST'] ?? '';
        json_response(true, [
            'room_id'      => $roomId,
            'dir'          => $roomId . '/',
            'rolldian_url' => "https://{$host}/{$roomId}/rolldian.txt",
            'yonghu_url'   => "https://{$host}/{$roomId}/yonghu.txt",
            'dalao_url'    => "https://{$host}/{$roomId}/dalao.txt",
        ]);
        break;

    // 2. 追加用户名到 yonghu.txt（去重）
    case 'append_user':
        $roomId   = require_room_id();
        $username = trim((string)($_REQUEST['username'] ?? ''));
        if ($username === '') {
            json_response(false, null, 'username 不能为空');
        }

        $dir  = room_dir($roomId);
        ensure_dir($dir);
        $file = $dir . 'yonghu.txt';

        $existing = [];
        if (is_file($file)) {
            $lines = file($file, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES);
            if ($lines !== false) {
                foreach ($lines as $line) {
                    $existing[$line] = true;
                }
            }
        }

        $stored = false;
        if (!isset($existing[$username])) {
            safe_write($file, $username . "\n", true);
            $stored = true;
        }

        json_response(true, [
            'room_id'  => $roomId,
            'username' => $username,
            'stored'   => $stored,
        ]);
        break;

    // 3. 获取 roll 范围（解析 rolldian.txt）
    case 'get_roll_range':
        $roomId = require_room_id();
        $dir    = room_dir($roomId);
        ensure_dir($dir);
        $file   = $dir . 'rolldian.txt';

        $raw = trim(safe_read($file));
        if ($raw === '') {
            // 默认 roll 范围 1~8000
            $raw = '1----8000';
            safe_write($file, $raw . "\n", false);
        }

        $min = 1;
        $max = 8800;
        if (strpos($raw, '----') !== false) {
            [$a, $b] = explode('----', $raw, 2);
            $a = (int)$a;
            $b = (int)$b;
            if ($a > 0 && $b >= $a) {
                $min = $a;
                $max = $b;
            }
        }

        json_response(true, [
            'room_id' => $roomId,
            'min'     => $min,
            'max'     => $max,
            'raw'     => $raw,
        ]);
        break;

    // 4. 设置 roll 范围（可选）
    case 'set_roll_range':
        $roomId = require_room_id();
        $min    = (int)($_REQUEST['min'] ?? 1);
        $max    = (int)($_REQUEST['max'] ?? 8800);
        if ($min <= 0 || $max < $min) {
            json_response(false, null, 'min/max 参数不合法');
        }

        $dir  = room_dir($roomId);
        ensure_dir($dir);
        $file = $dir . 'rolldian.txt';

        $raw = $min . '----' . $max;
        safe_write($file, $raw . "\n", false);

        json_response(true, [
            'room_id' => $roomId,
            'min'     => $min,
            'max'     => $max,
            'raw'     => $raw,
        ]);
        break;

    // 5. 获取 dalao 配置（只读，不清空，支持多条记录）
    case 'get_dalao':
        $roomId = require_room_id();
        $dir    = room_dir($roomId);
        ensure_dir($dir);
        $file   = $dir . 'dalao.txt';

        $content = trim(safe_read($file));
        if ($content === '') {
            json_response(true, ['room_id' => $roomId, 'list' => []]);
        }

        $lines = preg_split('/\r\n|\r|\n/', $content);
        $list  = [];
        foreach ($lines as $line) {
            $line = trim($line);
            if ($line === '') {
                continue;
            }
            if (strpos($line, '----') === false) {
                continue;
            }
            [$u, $v] = explode('----', $line, 2);
            $u = trim($u);
            $v = (int)trim($v);
            if ($u === '' || $v <= 0) {
                continue;
            }
            $list[] = [
                'username'   => $u,
                'fixed_roll' => $v,
            ];
        }

        json_response(true, [
            'room_id' => $roomId,
            'list'    => $list,
        ]);
        break;

    // 6. 设置 dalao 配置（覆盖写入，仍支持单条）
    case 'set_dalao':
        $roomId   = require_room_id();
        $username = trim((string)($_REQUEST['username'] ?? ''));
        $fixed    = (int)($_REQUEST['fixed_roll'] ?? 0);
        if ($username === '' || $fixed <= 0) {
            json_response(false, null, 'username 或 fixed_roll 无效');
        }

        $dir  = room_dir($roomId);
        ensure_dir($dir);
        $file = $dir . 'dalao.txt';

        safe_write($file, $username . '----' . $fixed . "\n", false);

        json_response(true, [
            'room_id'    => $roomId,
            'username'   => $username,
            'fixed_roll' => $fixed,
        ]);
        break;

    // 7. 清理 dalao.txt（客户端在真正使用完一次后调用）
    case 'clear_dalao':
        $roomId   = require_room_id();
        $username = trim((string)($_REQUEST['username'] ?? ''));
        $dir      = room_dir($roomId);
        ensure_dir($dir);
        $file     = $dir . 'dalao.txt';

        // 未指定用户名则清空整个文件（兼容旧逻辑）
        if ($username === '') {
            safe_write($file, "", false);
            json_response(true, [
                'room_id' => $roomId,
                'cleared' => 'all',
            ]);
        }

        $lines = [];
        if (is_file($file)) {
            $rawLines = file($file, FILE_IGNORE_NEW_LINES);
            if ($rawLines !== false) {
                foreach ($rawLines as $line) {
                    $line = trim($line);
                    if ($line === '') {
                        continue;
                    }
                    if (strpos($line, '----') === false) {
                        continue;
                    }
                    [$u, $v] = explode('----', $line, 2);
                    if (trim($u) === $username) {
                        // 跳过要清理的用户名
                        continue;
                    }
                    $lines[] = $line;
                }
            }
        }
        $out = $lines === [] ? "" : (implode("\n", $lines) . "\n");
        safe_write($file, $out, false);

        json_response(true, [
            'room_id'  => $roomId,
            'username' => $username,
            'cleared'  => true,
        ]);
        break;

    default:
        json_response(false, null, '未知操作 op');
}



