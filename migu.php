<?php
/**
 * migu.php - migu video channel playurl proxy
 *
 * 访问方式：
 *   /migu.php                  全部频道列表（网页，可点即播；搜索框可按名称/ID 过滤）
 *   /migu.php?fmt=m3u          M3U 播放列表（播放器直接加载，点条目即取流）
 *   /migu.php?fmt=txt          自定义 txt 源（TVBox / DIYP 等，按分组 #genre#）
 *   /migu.php?fmt=json         JSON 清单
 *   /migu.php?id=list          同上 JSON 清单（兼容旧用法）
 *   /migu.php?id=CCTV1         播放指定频道（频道名大小写不敏感，也可直接传数字 channelID）
 *   /migu.php?host=IP:端口      反代 / 改端口时强制指定列表里的地址前缀
 */

const DEFAULT_UA = 'Dalvik/2.1.0 (Linux; U; Android 15; XIAOMI-15 Build/TP1A.220624.014)';
const DEFAULT_EDS_LOGIN_URL = 'http://aikanlive.miguvideo.com:8082/EDS/JSON/Login';
const DEFAULT_GETTIME_URL = 'http://aikanvod.miguvideo.com/video/p/getTime.jsp?vt=9';
const DEFAULT_BUSINESS_TYPE = 'BTV';
const DEFAULT_CHANNEL_ID = '265667645';

// 2026 新版鉴权：咪咕爱看 9.6.7 内置硬编码密钥（AES-256-GCM）
// 逆向自 com.shinemo.miguaikan.MyApplication.commonInit() 与 AesGcmEncryptUtil
const SECRET_KEY = '1f2a00ddb0E0EBc5Fab7933cCAaFf62efDcab4eeEf5ad50c64CeFA5AbbbFeee6';
const ANDROID_ID = '0123456789abcdef'; // 16 位十六进制，可按需替换
const TERMINAL_VENDOR = 'XiaoMi';
const TERMINAL_MODEL = 'XIAOMI-15';
const CHANNEL_INFO = '00990103';

const LOGIN_STATE_CACHE_KEY = 'migu:login_state';
const LOGIN_STATE_TTL = 1200;

const PLAYURL_CACHE_PREFIX = 'migu:playurl:';
const PLAYURL_TTL = 600;

const AUTH_EXPIRED_CODES = [
    '-2',
    '125023001',
    '125023002',
    '125023003',
    '125023004',
    '125023005',
    '125023006',
    '125023007',
    '125023008',
    '125023009',
    '125023010',
    '125023011',
    '125023012',
];

/**
 * 频道名 → channelID 对照表
 * 用法：/migu.php?id=CCTV1  等价于  /migu.php?id=265183188
 * 名称大小写不敏感（cctv1 也可以）；CCTV5+ 里的 + 在 URL 中会被解成空格，已做兼容。
 * 原列表中 CCTV1、CCTV5+ 各重复一次，此处已去重。
 * 注：CGTN***语 名称照抄自原表，如需改名直接改下面的键即可。
 */
const CHANNEL_ALIAS = [
    // ===== CCTV =====
    'CCTV1'      => '265183188',
    'CCTV2'      => '265667329',
    'CCTV3'      => '265667206',
    'CCTV4'      => '265667639',
    'CCTV4欧洲'  => '265667313',
    'CCTV4美洲'  => '265667335',
    'CCTV5'      => '265667565',
    'CCTV5+'     => '265106763',
    'CCTV6'      => '265667482',
    'CCTV7'      => '265667268',
    'CCTV8'      => '265667466',
    'CCTV9'      => '265667202',
    'CCTV9纪录'  => '265218920',
    'CCTV10'     => '265667631',
    'CCTV11'     => '265667429',
    'CCTV12'     => '265667607',
    'CCTV13'     => '1139280199',
    'CCTV14'     => '265667325',
    'CCTV15'     => '265667535',
    'CCTV17'     => '265667526',
    // ===== CGTN =====
    'CGTN***语'  => '265219154',
    'CGTN西班牙语' => '265218872',
    'CGTN法语'   => '265219025',
    'CGTN俄语'   => '265218806',
    // ===== 央视衍生 / 纪录 =====
    '老故事'     => '810326846',
    '发现之旅'   => '810326624',
    '中学生'     => '810326679',
    '大湾区卫视' => '265218882',
    '游戏风云'   => '265667664',
    '赛事最经典' => '265218921',
    '体坛名栏汇' => '265218759',
    '四海钓鱼'   => '265667494',
    '新片放映厅' => '265218930',
    '追剧少女'   => '265218878',
    '江苏教育'   => '265219146',
    '山东教育'   => '265218942',
    // ===== 卫视 =====
    '东方卫视'   => '1098710943',
    '江苏卫视'   => '264104188',
    '广东卫视'   => '263541274',
    '江西卫视'   => '810783159',
    '河南卫视'   => '1008007050',
    '陕西卫视'   => '816409120',
    '湖北卫视'   => '1066830679',
    '吉林卫视'   => '1066865348',
    '青海卫视'   => '1066885177',
    '东南卫视'   => '810326620',
    '海南卫视'   => '1066884988',
    '海峡卫视'   => '810326850',
    // ===== 电影 / 剧场 =====
    'CHC家庭影院' => '265667645',
    'CHC动作电影' => '265218967',
    '热剧联播'   => '265218955',
    '高清大片'   => '265218862',
    '咪咕云上电影院' => '265219029',
    // ===== 熊猫频道 =====
    '熊猫频道'   => '265667599',
    '熊猫频道1'  => '265219065',
    '熊猫频道2'  => '265218959',
    '熊猫频道3'  => '265218910',
    '熊猫频道4'  => '265218991',
    '熊猫频道6'  => '265218934',
    '熊猫频道7'  => '265219037',
    '熊猫频道8'  => '265218971',
    '熊猫频道9'  => '265218886',
    '熊猫频道10' => '265218794',
];

if (PHP_SAPI === 'cli' && empty($_GET) && isset($argv[1])) {
    parse_str($argv[1], $_GET);
}

/**
 * 当前脚本自身的可访问基址（含协议与端口，不含查询串）。
 * 反代 / 改端口导致地址不对时，可用 ?host=192.168.1.254:880 强制指定。
 */
function self_base_url(): string
{
    $override = isset($_GET['host']) ? trim((string) $_GET['host']) : '';
    if ($override !== '') {
        $base = preg_replace('#^https?://#i', '', rtrim($override, '/'));
    } else {
        $https = !empty($_SERVER['HTTPS']) && strtolower((string) $_SERVER['HTTPS']) !== 'off';
        $host = isset($_SERVER['HTTP_X_FORWARDED_HOST']) && (string) $_SERVER['HTTP_X_FORWARDED_HOST'] !== ''
            ? (string) $_SERVER['HTTP_X_FORWARDED_HOST']
            : (string) ($_SERVER['HTTP_HOST'] ?? ($_SERVER['SERVER_NAME'] ?? ''));
        if ($host === '') {
            $host = '127.0.0.1';
        }
        if (strpos($host, ':') === false && !empty($_SERVER['SERVER_PORT'])) {
            $port = (string) $_SERVER['SERVER_PORT'];
            if ($port !== '' && $port !== ($https ? '443' : '80')) {
                $host .= ':' . $port;
            }
        }
        $base = ($https ? 'https://' : 'http://') . $host;
    }
    $script = isset($_SERVER['SCRIPT_NAME']) && (string) $_SERVER['SCRIPT_NAME'] !== ''
        ? (string) $_SERVER['SCRIPT_NAME']
        : basename((string) __FILE__);
    return rtrim((string) $base, '/') . '/' . ltrim($script, '/');
}

/** 按频道名归组，新增频道无需维护分组表 */
function channel_group(string $name): string
{
    if (preg_match('/^CCTV/i', $name) === 1) {
        return '央视';
    }
    if (preg_match('/^CGTN/i', $name) === 1) {
        return 'CGTN';
    }
    if (preg_match('/^熊猫频道/u', $name) === 1) {
        return '熊猫频道';
    }
    if (preg_match('/卫视$/u', $name) === 1) {
        return '卫视';
    }
    if (preg_match('/教育/u', $name) === 1) {
        return '教育';
    }
    return '其他';
}

/** 全频道行：name / channelID / group / 可直接放进播放器的完整地址 */
function channel_rows(): array
{
    $base = self_base_url();
    $rows = [];
    foreach (CHANNEL_ALIAS as $alias => $channelId) {
        $name = (string) $alias;
        $id = (string) $channelId;
        $rows[] = [
            'name' => $name,
            'channelID' => $id,
            'group' => channel_group($name),
            'url' => $base . '?id=' . rawurlencode($id),
        ];
    }
    return $rows;
}

function channel_list_payload(): array
{
    $rows = channel_rows();
    $list = [];
    foreach ($rows as $row) {
        $list[] = [
            'name' => $row['name'],
            'channelID' => $row['channelID'],
            'group' => $row['group'],
            'url' => $row['url'],
        ];
    }
    return [
        'ok' => true,
        'total' => count($list),
        'tip' => '用法：/migu.php?id=频道名 或 /migu.php?id=数字channelID；播放器取列表用 /migu.php?fmt=m3u 或 ?fmt=txt。',
        'formats' => [
            'html' => self_base_url(),
            'm3u' => self_base_url() . '?fmt=m3u',
            'txt' => self_base_url() . '?fmt=txt',
            'json' => self_base_url() . '?fmt=json',
        ],
        'channels' => $list,
    ];
}

function respond_text(string $body, string $mime = 'text/plain; charset=utf-8'): void
{
    if (!headers_sent()) {
        http_response_code(200);
        header('Content-Type: ' . $mime);
        header('Cache-Control: no-store');
    }
    echo $body;
    exit;
}

/** M3U / M3U8 播放列表，可直接被播放器加载 */
function respond_m3u(): void
{
    $lines = ['#EXTM3U'];
    foreach (channel_rows() as $row) {
        $lines[] = sprintf(
            '#EXTINF:-1 tvg-id="%s" tvg-name="%s" group-title="%s",%s',
            $row['channelID'],
            $row['name'],
            $row['group'],
            $row['name']
        );
        $lines[] = $row['url'];
    }
    respond_text(implode("\n", $lines) . "\n", 'application/vnd.apple.mpegurl; charset=utf-8');
}

/** 自定义 txt 源格式（TVBox / DIYP 等），按分组 #genre# 输出 */
function respond_txt_source(): void
{
    $groups = [];
    foreach (channel_rows() as $row) {
        if (!isset($groups[$row['group']])) {
            $groups[$row['group']] = [];
        }
        $groups[$row['group']][] = $row;
    }
    $out = [];
    foreach ($groups as $group => $rows) {
        $out[] = $group . ',#genre#';
        foreach ($rows as $row) {
            $out[] = $row['name'] . ',' . $row['url'];
        }
    }
    respond_text(implode("\n", $out) . "\n");
}

/** 网页版频道列表：点开即播，可搜索、可复制单频道地址 */
function respond_html_page(): void
{
    $rows = channel_rows();
    $groups = [];
    foreach ($rows as $row) {
        if (!isset($groups[$row['group']])) {
            $groups[$row['group']] = [];
        }
        $groups[$row['group']][] = $row;
    }
    $base = self_base_url();
    $m3uUrl = $base . '?fmt=m3u';
    $txtUrl = $base . '?fmt=txt';
    $total = count($rows);

    $esc = static function (string $value): string {
        return htmlspecialchars($value, ENT_QUOTES, 'UTF-8');
    };

    $html = [];
    $html[] = '<!DOCTYPE html>';
    $html[] = '<html lang="zh-CN"><head><meta charset="utf-8">';
    $html[] = '<meta name="viewport" content="width=device-width,initial-scale=1">';
    $html[] = '<title>咪咕频道列表</title>';
    $html[] = '<style>'
        . 'body{margin:0;background:#0f1115;color:#e8eaed;font-family:"PingFang SC","Microsoft YaHei",sans-serif;}'
        . '.wrap{max-width:860px;margin:0 auto;padding:16px 14px 40px;}'
        . 'h1{font-size:20px;margin:6px 0 4px;}'
        . '.sub{color:#9aa0a6;font-size:13px;margin:0 0 14px;}'
        . '.box{background:#171a21;border:1px solid #262b36;border-radius:10px;padding:12px;margin-bottom:14px;}'
        . '.box b{color:#7fd1ae;font-size:13px;}'
        . '.box a{color:#8ab4f8;font-size:13px;text-decoration:none;}'
        . '.box .row{display:flex;flex-wrap:wrap;gap:8px;align-items:center;margin-top:8px;font-size:13px;}'
        . 'input#q{width:100%;box-sizing:border-box;padding:10px 12px;border-radius:8px;border:1px solid #2c3340;background:#0f1115;color:#e8eaed;font-size:14px;}'
        . 'h2{font-size:14px;color:#7fd1ae;margin:18px 0 8px;font-weight:600;}'
        . 'h2 span{color:#9aa0a6;font-weight:400;font-size:12px;margin-left:6px;}'
        . '.item{display:flex;align-items:center;gap:10px;padding:9px 10px;border-bottom:1px solid #20242d;font-size:14px;}'
        . '.item:hover{background:#171a21;}'
        . '.n{flex:1;color:#e8eaed;text-decoration:none;}'
        . '.id{color:#5f6670;font-size:12px;font-family:monospace;}'
        . '.go{color:#0f1115;background:#7fd1ae;border-radius:6px;padding:3px 10px;font-size:12px;text-decoration:none;}'
        . '.cp{background:#262b36;color:#9aa0a6;border:0;border-radius:6px;padding:4px 9px;font-size:12px;cursor:pointer;}'
        . '.empty{color:#9aa0a6;font-size:13px;padding:14px 0;display:none;}'
        . '</style></head><body><div class="wrap">';
    $html[] = '<h1>咪咕频道列表</h1>';
    $html[] = '<p class="sub">共 ' . $total . ' 个频道，点频道名或"播放"直接播放；本页面不带参数打开即可看到全部频道。</p>';
    $html[] = '<div class="box"><b>播放器列表地址</b>'
        . '<div class="row"><a href="' . $esc($m3uUrl) . '">M3U 播放列表</a>'
        . '<button class="cp" data-url="' . $esc($m3uUrl) . '">复制M3U</button>'
        . '<a href="' . $esc($txtUrl) . '">TXT 自定义源</a>'
        . '<button class="cp" data-url="' . $esc($txtUrl) . '">复制TXT</button></div>'
        . '<div class="sub" style="margin:8px 0 0">单频道直链：' . $esc($base) . '?id=265183188（CCTV1）</div></div>';
    $html[] = '<input id="q" type="search" placeholder="搜索频道名或ID，例如 cctv13">';

    foreach ($groups as $group => $items) {
        $html[] = '<section><h2>' . $esc((string) $group) . '<span>' . count($items) . '</span></h2>';
        foreach ($items as $item) {
            $key = $esc(strtolower($item['name'] . ' ' . $item['channelID']));
            $html[] = '<div class="item" data-k="' . $key . '">'
                . '<a class="n" href="' . $esc($item['url']) . '">' . $esc($item['name']) . '</a>'
                . '<span class="id">' . $esc($item['channelID']) . '</span>'
                . '<a class="go" href="' . $esc($item['url']) . '">播放</a>'
                . '<button class="cp" data-url="' . $esc($item['url']) . '">复制</button>'
                . '</div>';
        }
        $html[] = '</section>';
    }

    $html[] = '<p class="empty" id="empty">没有匹配的频道</p>';
    $html[] = '</div><script>'
        . 'function cp(t){var ta=document.createElement("textarea");ta.value=t;'
        . 'ta.style.position="fixed";ta.style.opacity="0";document.body.appendChild(ta);ta.select();'
        . 'try{document.execCommand("copy");}catch(e){}document.body.removeChild(ta);}'
        . 'document.querySelectorAll(".cp").forEach(function(b){b.addEventListener("click",function(ev){'
        . 'ev.preventDefault();cp(b.getAttribute("data-url"));var o=b.textContent;b.textContent="已复制";'
        . 'setTimeout(function(){b.textContent=o;},1200);});});'
        . 'var q=document.getElementById("q");'
        . 'q.addEventListener("input",function(){var v=q.value.trim().toLowerCase();var shown=0;'
        . 'document.querySelectorAll(".item").forEach(function(it){'
        . 'var hit=it.getAttribute("data-k").indexOf(v)>-1;it.style.display=hit?"":"none";if(hit){shown++;}});'
        . 'document.querySelectorAll("section").forEach(function(s){var any=false;'
        . 's.querySelectorAll(".item").forEach(function(i){if(i.style.display!=="none"){any=true;}});'
        . 's.style.display=any?"":"none";});'
        . 'document.getElementById("empty").style.display=shown?"none":"block";});'
        . '</script></body></html>';

    respond_text(implode("\n", $html), 'text/html; charset=utf-8');
}

/**
 * 列表分发：无 id 参数时的默认入口。
 * fmt=m3u / txt / json 给播放器与程序使用，默认（含网页 Accept）给可点击的 HTML 列表。
 */
function respond_channel_list(string $fmt): void
{
    if ($fmt === 'm3u' || $fmt === 'm3u8') {
        respond_m3u();
    }
    if ($fmt === 'txt') {
        respond_txt_source();
    }
    if ($fmt === 'json') {
        respond_json(channel_list_payload());
    }
    if ($fmt === '' && PHP_SAPI !== 'cli') {
        $accept = isset($_SERVER['HTTP_ACCEPT']) ? strtolower((string) $_SERVER['HTTP_ACCEPT']) : '';
        if (strpos($accept, 'mpegurl') !== false || strpos($accept, 'x-mpegurl') !== false) {
            respond_m3u();
        }
    }
    respond_html_page();
}


function respond_json(array $payload, int $status = 200): void
{
    if (!headers_sent()) {
        http_response_code($status);
        header('Content-Type: application/json; charset=utf-8');
    }
    echo json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT), PHP_EOL;
    exit;
}

function respond_redirect(string $url, int $status = 302): void
{
    $safeUrl = str_replace(["\r", "\n"], '', trim($url));
    if ($safeUrl === '') {
        respond_json([
            'ok' => false,
            'error' => '无法跳转：playURL 为空',
        ], 500);
    }
    if (PHP_SAPI === 'cli') {
        echo $safeUrl, PHP_EOL;
        exit;
    }
    if (!headers_sent()) {
        header('Location: ' . $safeUrl, true, $status);
    }
    exit;
}

/**
 * 咪咕新版 AES-256-GCM 加解密（逆向自 AesGcmEncryptUtil）
 * 数据结构: base64( ciphertext+tag(16) | IV(32) | AAD(32) )
 * 加密后经 urlencode；解密前先 urldecode。
 */
function mg_crypt_encode(string $plain): string
{
    $key = hex2bin(SECRET_KEY);
    $iv = random_bytes(32);
    $aad = random_bytes(32);
    $tag = '';
    $ct = openssl_encrypt($plain, 'aes-256-gcm', $key, OPENSSL_RAW_DATA, $iv, $tag, $aad, 16);
    if ($ct === false) {
        throw new RuntimeException('AES-GCM 加密失败: ' . openssl_error_string());
    }
    return urlencode(base64_encode($ct . $tag . $iv . $aad));
}

function mg_crypt_decode(string $payload): string
{
    $raw = base64_decode(urldecode($payload), true);
    if ($raw === false || strlen($raw) < 64) {
        throw new RuntimeException('signResponse 解码失败或长度不足: len=' . (is_string($raw) ? strlen($raw) : 0));
    }
    $total = strlen($raw);
    $cipher = substr($raw, 0, $total - 64);   // ciphertext + tag(16)
    $iv = substr($raw, $total - 64, 32);
    $aad = substr($raw, $total - 32, 32);
    $ct = substr($cipher, 0, -16);
    $tag = substr($cipher, -16);
    $key = hex2bin(SECRET_KEY);
    // PHP 的 openssl_decrypt 仅 7 个参数：tag 作为第 6、aad 作为第 7（tag_length 默认 16）
    $plain = openssl_decrypt($ct, 'aes-256-gcm', $key, OPENSSL_RAW_DATA, $iv, $tag, $aad);
    if ($plain === false) {
        throw new RuntimeException('AES-GCM 解密失败(tag 不匹配): ' . openssl_error_string());
    }
    return $plain;
}

/** 解密响应体中的 signResponse，返回数组 */
function decode_sign_response(array $data): array
{
    if (isset($data['signResponse']) && is_string($data['signResponse']) && $data['signResponse'] !== '') {
        $plain = mg_crypt_decode($data['signResponse']);
        $decoded = json_decode($plain, true);
        if (!is_array($decoded)) {
            throw new RuntimeException('signResponse 解密后非 JSON: ' . substr($plain, 0, 200));
        }
        return $decoded;
    }
    return $data;
}

function require_apcu(): void
{
    if (!function_exists('apcu_fetch') || !filter_var(ini_get('apc.enabled'), FILTER_VALIDATE_BOOLEAN)) {
        respond_json([
            'ok' => false,
            'error' => 'APCu 不可用：请确认已安装并启用 apcu 扩展。',
        ], 500);
    }
}

function normalize_cookie_pair(string $rawSetCookie): string
{
    if ($rawSetCookie === '') {
        return '';
    }
    $parts = explode(';', $rawSetCookie, 2);
    return trim($parts[0]);
}

function pick_ret_code(array $data): string
{
    foreach (['retCode', 'retcode', 'realStrRetCode'] as $k) {
        if (isset($data[$k]) && is_string($data[$k]) && $data[$k] !== '') {
            return $data[$k];
        }
    }
    if (isset($data['result']) && is_array($data['result'])) {
        foreach (['retCode', 'retcode'] as $k) {
            if (isset($data['result'][$k]) && is_string($data['result'][$k]) && $data['result'][$k] !== '') {
                return $data['result'][$k];
            }
        }
    }
    return '';
}

function pick_ret_msg(array $data): string
{
    foreach (['retMsg', 'retmsg', 'message', 'msg'] as $k) {
        if (isset($data[$k]) && is_string($data[$k]) && $data[$k] !== '') {
            return $data[$k];
        }
    }
    if (isset($data['result']) && is_array($data['result'])) {
        foreach (['retMsg', 'retmsg', 'message', 'msg'] as $k) {
            if (isset($data['result'][$k]) && is_string($data['result'][$k]) && $data['result'][$k] !== '') {
                return $data['result'][$k];
            }
        }
    }
    return '';
}

function need_relogin(int $statusCode, string $retCode, string $retMsg): bool
{
    if ($statusCode === 401 || $statusCode === 403) {
        return true;
    }
    if (in_array($retCode, AUTH_EXPIRED_CODES, true)) {
        return true;
    }
    $lower = strtolower($retMsg);
    foreach (['session', 'login', 'authenticate', 'expired', 'epgsession'] as $hint) {
        if (strpos($lower, $hint) !== false) {
            return true;
        }
    }
    return false;
}

function plus_one_numeric_string(string $n): string
{
    if ($n === '' || !preg_match('/^\d+$/', $n)) {
        throw new RuntimeException('channelID 必须是纯数字字符串，当前值: ' . $n);
    }
    $chars = str_split($n);
    $carry = 1;
    for ($i = count($chars) - 1; $i >= 0; $i--) {
        $digit = ord($chars[$i]) - 48 + $carry;
        if ($digit >= 10) {
            $chars[$i] = '0';
            $carry = 1;
        } else {
            $chars[$i] = chr($digit + 48);
            $carry = 0;
            break;
        }
    }
    if ($carry === 1) {
        array_unshift($chars, '1');
    }
    return implode('', $chars);
}

/**
 * 把 id 参数解析为 channelID。
 * - 纯数字：原样返回（兼容旧用法）。
 * - 频道名：查 CHANNEL_ALIAS（大小写不敏感）。
 * - URL 中的 "+" 会被 PHP 解析成空格，CCTV5+ 会变成 "CCTV5 "，这里做还原。
 * - 未知频道名：直接报错并给出可用列表，避免拿到空 ID 白跑一趟登录。
 */
function resolve_channel_id(string $raw, string &$matchedAlias): string
{
    $trimmed = trim($raw);
    if ($trimmed === '') {
        return DEFAULT_CHANNEL_ID;
    }
    if (preg_match('/^\d+$/', $trimmed)) {
        return $trimmed;
    }

    // URL 中的 + 会被 PHP 解析成空格（CCTV5+ → "CCTV5 "）。
    // 候选按优先级排列：先把空格还原成 +（正确命中 CCTV5+），再退回原样，最后去空格兜底。
    $candidates = [];
    $plusFirst = trim(str_replace(' ', '+', $raw));
    if ($plusFirst !== '') {
        $candidates[] = $plusFirst;
    }
    if (!in_array($trimmed, $candidates, true)) {
        $candidates[] = $trimmed;
    }
    $noSpace = str_replace(' ', '', $trimmed);
    if (!in_array($noSpace, $candidates, true)) {
        $candidates[] = $noSpace;
    }

    foreach ($candidates as $cand) {
        $upper = strtoupper($cand);
        foreach (CHANNEL_ALIAS as $alias => $channelId) {
            if (strtoupper((string) $alias) === $upper) {
                $matchedAlias = (string) $alias;
                return (string) $channelId;
            }
        }
    }

    respond_json([
        'ok' => false,
        'error' => '未知频道名：' . $trimmed . '。请用 id=list 查看全部可用频道名，或直接传数字 channelID。',
        'available' => array_keys(CHANNEL_ALIAS),
    ], 400);
}

function http_request(
    string $method,
    string $url,
    array $headers,
    ?string $body,
    int $timeout = 10
): array {
    $ch = curl_init($url);
    if ($ch === false) {
        return ['ok' => false, 'error' => 'curl_init 失败'];
    }

    $headerLines = [];
    foreach ($headers as $name => $value) {
        $headerLines[] = $name . ': ' . $value;
    }

    curl_setopt_array($ch, [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_HEADER => true,
        CURLOPT_TIMEOUT => $timeout,
        CURLOPT_FOLLOWLOCATION => false,
        CURLOPT_CUSTOMREQUEST => $method,
        CURLOPT_HTTPHEADER => $headerLines,
    ]);

    if ($body !== null) {
        curl_setopt($ch, CURLOPT_POSTFIELDS, $body);
    }

    $raw = curl_exec($ch);
    if ($raw === false) {
        $err = curl_error($ch);
        curl_close($ch);
        return ['ok' => false, 'error' => 'curl_exec 失败: ' . $err];
    }

    $status = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
    $headerSize = (int) curl_getinfo($ch, CURLINFO_HEADER_SIZE);
    curl_close($ch);

    $rawHeader = substr($raw, 0, $headerSize);
    $respBody = substr($raw, $headerSize);

    $headersOut = [];
    $setCookies = [];
    $lines = preg_split('/\r\n|\n|\r/', (string) $rawHeader);
    if ($lines !== false) {
        foreach ($lines as $line) {
            if (strpos($line, ':') === false) {
                continue;
            }
            [$k, $v] = explode(':', $line, 2);
            $name = trim($k);
            $value = trim($v);
            if ($name === '') {
                continue;
            }
            $lowerName = strtolower($name);
            if (!isset($headersOut[$lowerName])) {
                $headersOut[$lowerName] = $value;
            }
            if ($lowerName === 'set-cookie') {
                $setCookies[] = $value;
            }
        }
    }

    return [
        'ok' => true,
        'status' => $status,
        'body' => $respBody,
        'headers' => $headersOut,
        'set_cookies' => $setCookies,
    ];
}

function post_json_follow_302_once(
    string $url,
    array $payload,
    array $headers,
    int $timeout = 10
): array {
    $body = json_encode($payload, JSON_UNESCAPED_UNICODE);
    if ($body === false) {
        return ['ok' => false, 'error' => 'JSON 编码失败'];
    }
    $resp = http_request('POST', $url, $headers, $body, $timeout);
    if (!$resp['ok']) {
        return $resp;
    }
    if ((int) $resp['status'] === 302 && isset($resp['headers']['location'])) {
        $redirected = (string) $resp['headers']['location'];
        $h2 = $headers;
        unset($h2['isEncrypt']);
        $resp = http_request('POST', $redirected, $h2, $body, $timeout);
    }
    return $resp;
}

function find_cookie_raw(array $setCookies, string $keyword): string
{
    foreach ($setCookies as $line) {
        if (strpos($line, $keyword) !== false) {
            return $line;
        }
    }
    return '';
}

function build_cookie(array $state, bool $includeArrayid = true): string
{
    $parts = ['JSESSIONID=' . (string) ($state['session_id'] ?? '')];
    if (!empty($state['set_cookie_raw'])) {
        $pair = normalize_cookie_pair((string) $state['set_cookie_raw']);
        if ($pair !== '') {
            $parts[] = $pair;
        }
    }
    if ($includeArrayid && !empty($state['arrayid_raw'])) {
        $pair = normalize_cookie_pair((string) $state['arrayid_raw']);
        if ($pair !== '') {
            $parts[] = $pair;
        }
    }
    return implode('; ', $parts);
}

function login_eds(array &$state, string $phone, int $timeout): void
{
    $payload = [];
    if (preg_match('/^\d{11}$/', $phone)) {
        $payload['UserID'] = $phone;
    }
    $headers = [
        'User-Agent' => DEFAULT_UA,
        'Content-Type' => 'application/json; charset=UTF-8',
        'Accept' => '*/*',
        'Connection' => 'keep-alive',
        'isEncrypt' => '1',
    ];
    $resp = post_json_follow_302_once(DEFAULT_EDS_LOGIN_URL, $payload, $headers, $timeout);
    if (!$resp['ok']) {
        throw new RuntimeException($resp['error']);
    }
    if ((int) $resp['status'] < 200 || (int) $resp['status'] >= 300) {
        throw new RuntimeException('EDS 登录失败: HTTP ' . $resp['status'] . ', body=' . substr((string) $resp['body'], 0, 300));
    }

    $data = json_decode((string) $resp['body'], true);
    if (!is_array($data)) {
        throw new RuntimeException('EDS 返回非 JSON: ' . substr((string) $resp['body'], 0, 300));
    }
    // 新版 EDS 返回加密 signResponse，需解密
    $data = decode_sign_response($data);

    $baseUrl = rtrim((string) ($data['epgurl'] ?? ''), '/');
    $loginUrl = rtrim((string) ($data['epghttpsurl'] ?? $baseUrl), '/');
    if ($baseUrl === '') {
        throw new RuntimeException('EDS 未返回 epgurl');
    }

    $state['base_url'] = $baseUrl;
    $state['login_url'] = $loginUrl;
    $state['set_cookie_raw'] = find_cookie_raw((array) ($resp['set_cookies'] ?? []), 'premsisdn');
}

/** 获取 encryptToken: POST {base}/VSP/V3/ZJGetLoginParam (isEncrypt:1, 空 body) */
function get_login_param(array &$state, int $timeout): void
{
    $baseUrl = (string) ($state['base_url'] ?? '');
    $host = parse_url($baseUrl, PHP_URL_HOST) . (parse_url($baseUrl, PHP_URL_PORT) ? ':' . parse_url($baseUrl, PHP_URL_PORT) : '');
    $headers = [
        'User-Agent' => DEFAULT_UA,
        'Content-Type' => 'application/json; charset=UTF-8',
        'Accept' => '*/*',
        'Connection' => 'keep-alive',
        'isEncrypt' => '1',
        'Location' => $baseUrl,
        'Host' => $host,
    ];
    if (!empty($state['jsession_id'])) {
        $headers['EpgSession'] = 'JSESSIONID=' . $state['jsession_id'];
        $headers['Cookie'] = 'JSESSIONID=' . $state['jsession_id'];
    }
    $resp = http_request('POST', $baseUrl . '/VSP/V3/ZJGetLoginParam', $headers, '{}', $timeout);
    if (!$resp['ok']) {
        throw new RuntimeException($resp['error']);
    }
    $data = json_decode((string) $resp['body'], true);
    if (!is_array($data)) {
        throw new RuntimeException('ZJGetLoginParam 返回非 JSON: ' . substr((string) $resp['body'], 0, 200));
    }
    $data = decode_sign_response($data);
    $etoken = (string) ($data['encryptToken'] ?? '');
    if ($etoken === '') {
        throw new RuntimeException('ZJGetLoginParam 未拿到 encryptToken: ' . substr(json_encode($data), 0, 200));
    }
    $state['encrypt_token'] = $etoken;
}

function authenticate(array &$state, int $timeout): void
{
    $baseUrl = (string) ($state['base_url'] ?? '');
    if ($baseUrl === '') {
        throw new RuntimeException('base_url 为空，请先调用 login_eds');
    }

    $etoken = (string) ($state['encrypt_token'] ?? '');
    if ($etoken === '') {
        throw new RuntimeException('encrypt_token 为空，请先调用 get_login_param');
    }
    $host = parse_url($baseUrl, PHP_URL_HOST) . (parse_url($baseUrl, PHP_URL_PORT) ? ':' . parse_url($baseUrl, PHP_URL_PORT) : '');

    // authenticator = A.g(随机数$encryptToken$10086$$00.00.00.00$androidId$Reserved$CTC)
    $rnd = random_int(0, 99999998);
    $authPlain = $rnd . '$' . $etoken . '$10086$$00.00.00.00$' . ANDROID_ID . '$Reserved$CTC';
    $authenticator = mg_crypt_encode($authPlain);

    // VisitLoginInfo（继承 EPGLoginInfo 全部字段）
    $visit = [
        'authenticator' => $authenticator,
        'connectType' => '2',
        'OSVersion' => '13',
        'areaID' => '1',
        'channelInfo' => CHANNEL_INFO,
        'locale' => '1',
        'loginType' => '3',
        'physicalDeviceID' => ANDROID_ID,
        'softwareVersion' => '9.6.7$0$' . TERMINAL_MODEL,
        'templatelame' => 'default',
        'terminalType' => 'AndroidPhone',
        'terminalVendor' => TERMINAL_VENDOR,
        'timeZone' => '+0800',
        'userGroup' => '-1',
    ];
    $visitJson = json_encode($visit, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    if ($visitJson === false) {
        throw new RuntimeException('VisitLoginInfo JSON 编码失败');
    }
    // EncryptRequest{ sign: A.g(visitJson) }
    $payload = ['sign' => mg_crypt_encode($visitJson)];

    $headers = [
        'User-Agent' => DEFAULT_UA,
        'Content-Type' => 'application/json; charset=UTF-8',
        'Accept' => '*/*',
        'Connection' => 'keep-alive',
        'isEncrypt' => '1',
        'Location' => $baseUrl,
        'Host' => $host,
    ];
    if (!empty($state['jsession_id'])) {
        $headers['EpgSession'] = 'JSESSIONID=' . $state['jsession_id'];
        $headers['Cookie'] = 'JSESSIONID=' . $state['jsession_id'];
    }

    $url = $baseUrl . '/EPG/VPE/PHONE/Authenticate';
    $body = json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    if ($body === false) {
        throw new RuntimeException('Authenticate JSON 编码失败');
    }
    $resp = http_request('POST', $url, $headers, $body, $timeout);
    if (!$resp['ok']) {
        throw new RuntimeException($resp['error']);
    }
    if ((int) $resp['status'] < 200 || (int) $resp['status'] >= 300) {
        throw new RuntimeException('Authenticate 失败: HTTP ' . $resp['status'] . ', body=' . substr((string) $resp['body'], 0, 500));
    }

    $data = json_decode((string) $resp['body'], true);
    if (!is_array($data)) {
        throw new RuntimeException('Authenticate 返回非 JSON: ' . substr((string) $resp['body'], 0, 500));
    }
    $data = decode_sign_response($data);

    $retCode = pick_ret_code($data);
    if ($retCode !== '' && $retCode !== '0' && $retCode !== '000000000') {
        throw new RuntimeException('Authenticate retCode=' . $retCode);
    }

    $sessionId = '';
    if (isset($data['sessionID']) && is_string($data['sessionID'])) {
        $sessionId = trim($data['sessionID']);
    } elseif (isset($data['sessionid']) && is_string($data['sessionid'])) {
        $sessionId = trim($data['sessionid']);
    } elseif (isset($data['result']) && is_array($data['result'])) {
        if (isset($data['result']['sessionID']) && is_string($data['result']['sessionID'])) {
            $sessionId = trim($data['result']['sessionID']);
        } elseif (isset($data['result']['sessionid']) && is_string($data['result']['sessionid'])) {
            $sessionId = trim($data['result']['sessionid']);
        }
    }

    if ($sessionId === '') {
        throw new RuntimeException('未拿到 sessionID/sessionid');
    }
    $state['session_id'] = $sessionId;
}

function refresh_arrayid(array &$state, int $timeout): void
{
    $sess = !empty($state['session_id']) ? $state['session_id'] : ($state['jsession_id'] ?? '');
    $headers = [
        'User-Agent' => DEFAULT_UA,
        'Accept' => '*/*',
        'Connection' => 'keep-alive',
        'EpgSession' => 'JSESSIONID=' . $sess,
        'Location' => (string) ($state['base_url'] ?? ''),
        'Cookie' => 'JSESSIONID=' . $sess,
    ];
    $resp = http_request('GET', DEFAULT_GETTIME_URL, $headers, null, $timeout);
    if (!$resp['ok']) {
        throw new RuntimeException($resp['error']);
    }
    $arr = find_cookie_raw((array) ($resp['set_cookies'] ?? []), 'arrayid');
    if ($arr !== '') {
        $state['arrayid_raw'] = $arr;
    }
    // 同时捕获 getTime 下发的 JSESSIONID（备用）
    $jsc = find_cookie_raw((array) ($resp['set_cookies'] ?? []), 'JSESSIONID');
    if ($jsc !== '' && preg_match('/JSESSIONID=([^;]+)/i', $jsc, $m)) {
        $state['jsession_id'] = trim($m[1], '"');
    }
}

/** 访问 getTime 接口获取初始 JSESSIONID（EPG 会话前置） */
function get_server_time(array &$state, int $timeout): void
{
    $headers = [
        'User-Agent' => DEFAULT_UA,
        'Accept' => '*/*',
        'Connection' => 'keep-alive',
    ];
    $resp = http_request('GET', DEFAULT_GETTIME_URL, $headers, null, $timeout);
    if (!$resp['ok']) {
        throw new RuntimeException($resp['error']);
    }
    $jsc = find_cookie_raw((array) ($resp['set_cookies'] ?? []), 'JSESSIONID');
    if ($jsc !== '' && preg_match('/JSESSIONID=([^;]+)/i', $jsc, $m)) {
        $state['jsession_id'] = trim($m[1], '"');
    }
}

function run_login_flow(string $phone, int $timeout): array
{
    $state = [
        'base_url' => '',
        'login_url' => '',
        'session_id' => '',
        'jsession_id' => '',
        'encrypt_token' => '',
        'set_cookie_raw' => '',
        'arrayid_raw' => '',
    ];
    login_eds($state, $phone, $timeout);
    get_server_time($state, $timeout);
    get_login_param($state, $timeout);
    authenticate($state, $timeout);
    refresh_arrayid($state, $timeout);
    return $state;
}

function play_channel(array $state, string $businessType, string $channelID, string $mediaID, int $timeout): array
{
    $baseUrl = (string) ($state['base_url'] ?? '');
    if ($baseUrl === '') {
        throw new RuntimeException('base_url 为空');
    }
    $parts = parse_url($baseUrl);
    if (!is_array($parts) || empty($parts['host'])) {
        throw new RuntimeException('base_url 解析失败: ' . $baseUrl);
    }
    $host = (string) $parts['host'];
    if (isset($parts['port'])) {
        $host .= ':' . (string) $parts['port'];
    }

    $bodyArr = [
        'IDType' => 0,
        'businessType' => $businessType,
        'channelID' => $channelID,
        'mediaID' => $mediaID,
    ];
    $body = json_encode($bodyArr, JSON_UNESCAPED_UNICODE);
    if ($body === false) {
        throw new RuntimeException('PlayChannel JSON 编码失败');
    }

    $headers = [
        'User-Agent' => DEFAULT_UA,
        'isEncrypt' => '0',
        'EpgSession' => 'JSESSIONID=' . (string) ($state['session_id'] ?? ''),
        'Location' => $baseUrl,
        'Cookie' => build_cookie($state, true),
        'Content-Type' => 'application/json; charset=UTF-8',
        'Accept' => '*/*',
        'Host' => $host,
        'Connection' => 'keep-alive',
    ];
    $url = $baseUrl . '/VSP/V3/PlayChannel';
    $resp = http_request('POST', $url, $headers, $body, $timeout);
    if (!$resp['ok']) {
        throw new RuntimeException($resp['error']);
    }
    $data = json_decode((string) $resp['body'], true);
    if (!is_array($data)) {
        $data = [];
    }
    return [
        'status' => (int) $resp['status'],
        'data' => $data,
        'raw_body' => (string) $resp['body'],
    ];
}

function fetch_login_state(bool $force, string $phone, int $timeout, array &$debugLog): array
{
    if (!$force) {
        $ok = false;
        $cached = apcu_fetch(LOGIN_STATE_CACHE_KEY, $ok);
        if ($ok && is_array($cached) && !empty($cached['base_url']) && !empty($cached['session_id'])) {
            $debugLog[] = '[cache] 命中登录态缓存';
            return $cached;
        }
    }
    $debugLog[] = '[login] 重新登录并刷新登录态缓存';
    $state = run_login_flow($phone, $timeout);
    apcu_store(LOGIN_STATE_CACHE_KEY, $state, LOGIN_STATE_TTL);
    return $state;
}

function main(): void
{
    $fmt = isset($_GET['fmt']) ? strtolower(trim((string) $_GET['fmt'])) : '';
    $idRaw = isset($_GET['id']) ? trim((string) $_GET['id']) : null;

    // 不带 id（或 id 为空）：直接给出全部可播放频道列表，不再默认播放某个频道。
    // 默认返回可点击的网页列表；?fmt=m3u 给播放器加载，?fmt=txt 给自定义源，?fmt=json 给程序。
    if ($idRaw === null || $idRaw === '') {
        respond_channel_list($fmt);
    }

    // id=list：保留旧行为，返回 JSON 频道名清单（不触发登录）
    if (strtolower($idRaw) === 'list') {
        respond_json(channel_list_payload());
    }

    // 列表类请求不需要 APCu，只有真正取播放地址才检查
    require_apcu();

    $matchedAlias = '';
    $channelIDRaw = isset($_GET['id']) ? (string) $_GET['id'] : DEFAULT_CHANNEL_ID;
    $channelID = resolve_channel_id($channelIDRaw, $matchedAlias);
    $businessType = isset($_GET['type']) ? trim((string) $_GET['type']) : DEFAULT_BUSINESS_TYPE;
    $mid = isset($_GET['mid']) ? trim((string) $_GET['mid']) : '';
    $force = isset($_GET['force']) && (string) $_GET['force'] === '1';
    $phone = isset($_GET['phone']) ? trim((string) $_GET['phone']) : '';
    $debug = isset($_GET['debug']) && (string) $_GET['debug'] === '1';
    $jsonMode = isset($_GET['json']) ? strtolower(trim((string) $_GET['json'])) : 'noshow';
    if ($jsonMode !== 'show') {
        $jsonMode = 'noshow';
    }
    $timeout = 10;

    if ($channelID === '') {
        $channelID = DEFAULT_CHANNEL_ID;
    }
    if ($businessType === '') {
        $businessType = DEFAULT_BUSINESS_TYPE;
    }

    $debugLog = [];
    $mediaID = ($mid !== '') ? $mid : plus_one_numeric_string($channelID);
    $playCacheKey = PLAYURL_CACHE_PREFIX . $channelID;
    $ok = false;
    $cachedPlayURL = apcu_fetch($playCacheKey, $ok);
    if ($ok && is_string($cachedPlayURL) && $cachedPlayURL !== '') {
        if ($jsonMode !== 'show') {
            respond_redirect($cachedPlayURL, 302);
        }
        $resp = [
            'ok' => true,
            'source' => 'playurl_cache',
            'channelAlias' => $matchedAlias,
            'channelID' => $channelID,
            'businessType' => $businessType,
            'mediaID' => $mediaID,
            'playURL' => $cachedPlayURL,
            'cache_ttl_seconds' => PLAYURL_TTL,
            'json_mode' => $jsonMode,
        ];
        if ($debug) {
            $resp['debug'] = ['[cache] 命中 playURL 缓存'];
        }
        respond_json($resp, 200);
    }

    try {
        $state = fetch_login_state($force, $phone, $timeout, $debugLog);

        $playResp = play_channel($state, $businessType, $channelID, $mediaID, $timeout);
        $retCode = pick_ret_code((array) $playResp['data']);
        $retMsg = pick_ret_msg((array) $playResp['data']);

        if (need_relogin((int) $playResp['status'], $retCode, $retMsg)) {
            $debugLog[] = '[retry] 检测到会话可能失效，自动重登并重试一次';
            $state = run_login_flow($phone, $timeout);
            apcu_store(LOGIN_STATE_CACHE_KEY, $state, LOGIN_STATE_TTL);
            $playResp = play_channel($state, $businessType, $channelID, $mediaID, $timeout);
            $retCode = pick_ret_code((array) $playResp['data']);
            $retMsg = pick_ret_msg((array) $playResp['data']);
        }

        $data = (array) $playResp['data'];
        $playURL = isset($data['playURL']) && is_string($data['playURL']) ? trim($data['playURL']) : '';
        if ($playURL !== '') {
            apcu_store($playCacheKey, $playURL, PLAYURL_TTL);
            $debugLog[] = '[cache] 已写入 playURL 缓存，key=' . $playCacheKey;
            if ($jsonMode !== 'show') {
                respond_redirect($playURL, 302);
            }
        }

        $out = [
            'ok' => true,
            'source' => 'api',
            'channelAlias' => $matchedAlias,
            'channelID' => $channelID,
            'businessType' => $businessType,
            'mediaID' => $mediaID,
            'status' => (int) $playResp['status'],
            'retCode' => $retCode,
            'retMsg' => $retMsg,
            'playURL' => $playURL,
            'playURL_cached' => $playURL !== '',
            'cache_ttl_seconds' => PLAYURL_TTL,
            'json_mode' => $jsonMode,
            'response' => $data,
        ];
        if ($debug) {
            $out['debug'] = $debugLog;
        }
        respond_json($out, 200);
    } catch (Throwable $e) {
        $err = [
            'ok' => false,
            'error' => $e->getMessage(),
            'channelID' => $channelID,
            'businessType' => $businessType,
            'mediaID' => isset($mediaID) ? $mediaID : '',
        ];
        if ($debug) {
            $err['debug'] = $debugLog;
        }
        respond_json($err, 500);
    }
}

main();
