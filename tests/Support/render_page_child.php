<?php
// Child process for UiLanguageConsistencyTest: renders one controller page the way public_html/index.php does
// (including the UI auto-translation output buffer) and prints the final HTML.
// argv: lang(ar|en) ControllerClass method userId requestUri [query]
if (!getenv('ENCRYPTION_KEY')) {
    putenv('ENCRYPTION_KEY=base64:qReEaY2ccT0ThiHgShKfM6gZd6JzZJH3upaZshbtGv4='); // same throwaway key as tests/phpunit.xml
}
require_once dirname(__DIR__, 2) . '/cron/bootstrap.php';
[, $lang, $class, $method, $uid, $uri] = $argv;
$query = $argv[6] ?? '';

$_COOKIE['tf_lang'] = $lang;
$_SERVER['REQUEST_METHOD'] = 'GET';
$_SERVER['REQUEST_URI'] = $uri . ($query !== '' ? '?' . $query : '');
$_SERVER['HTTP_HOST'] = 'localhost';
if ($query !== '') {
    parse_str($query, $_GET);
}
if (session_status() !== PHP_SESSION_ACTIVE) {
    $_SESSION = [];
}
$row = Database::getInstance()->query('SELECT * FROM users WHERE id = ?', [(int) $uid])[0] ?? null;
if (!$row) {
    fwrite(STDERR, 'no such user');
    exit(2);
}
unset($row['password'], $row['password_hash']);
$_SESSION['user'] = $row;
$_SESSION['user_id'] = (int) $uid;

foreach (['i18n.php', 'ui_autotranslate.php'] as $helper) {
    require_once APP_PATH . '/Helpers/' . $helper;
}
if (!tf_autotranslate_path_excluded((string) parse_url($uri, PHP_URL_PATH))) {
    ob_start($lang === 'ar' ? 'tf_autotranslate_ar_buffer' : 'tf_autotranslate_buffer');
}
$c = new $class();
$c->$method([]);
