<?php

declare(strict_types=1);

use App\Account\AccountInput;
use App\Entity\User;
use Stasis\Installer\Database;
use Stasis\Installer\Installation;
use Stasis\Installer\SetupProblem;
use Stasis\Installer\State;

ini_set('log_errors', '0');
require __DIR__.'/state.php';
require __DIR__.'/database.php';
require __DIR__.'/installation.php';
require __DIR__.'/view/page.php';

$method = $_SERVER['REQUEST_METHOD'] ?? '';
$domain = State::domain($_SERVER['HTTP_HOST'] ?? '');
if ($domain === null || !in_array($method, ['GET', 'POST'], true)) {
    http_response_code($domain === null ? 400 : 405);
    exit;
}
if ($method === 'POST' && (int) ($_SERVER['CONTENT_LENGTH'] ?? 0) > 32768) {
    http_response_code(413);
    exit;
}

$nonce = base64_encode(random_bytes(24));
header("Content-Security-Policy: default-src 'none'; script-src 'nonce-".$nonce."'; style-src 'nonce-".$nonce
    ."'; img-src 'self' data:; form-action 'self'; base-uri 'none'; frame-ancestors 'none'");
header('Content-Type: text/html; charset=UTF-8');

$private = $setupPrivate.'/private';
$installation = new Installation($setupWeb, $setupPrivate);
$view = [
    'step' => 'unlock',
    'nonce' => $nonce,
    'csrf' => '',
    'errors' => [],
    'values' => ['driver' => 'mysql'],
    'checks' => [],
    'appUrl' => '/',
    'codePath' => State::CODE,
];
$blocked = static function (int $status, string $message) use ($view): never {
    http_response_code($status);
    renderInstaller(array_replace($view, ['step' => 'blocked', 'errors' => [$message]]));
    exit;
};

$post = static function (string $key): string {
    $value = $_POST[$key] ?? null;

    return is_string($value) && strlen($value) <= 8192 ? $value : '';
};
$redirect = static function (): never {
    session_write_close();
    header('Location: /'.State::ENTRY, true, 303);
    exit;
};

try {
    $cookie = '__Host-stasis-setup';
    if ($installation->installed() && !isset($_COOKIE[$cookie])) {
        http_response_code(404);
        exit;
    }
    State::directory($private);
    if ((fileperms($private) & 0077) !== 0 || !is_writable($private)) {
        throw new RuntimeException('Invalid private setup state.');
    }
    $lock = State::lock($private.'/setup.lock');
    if ($lock === false) {
        header('Retry-After: 3');
        $blocked(503, 'Мастер занят. Обновите страницу через несколько секунд.');
    }

    // Re-read after acquiring the lock, including requests queued during publication.
    clearstatcache(true);
    State::directory($private.'/sessions');
    if ((fileperms($private.'/sessions') & 0077) !== 0) {
        throw new RuntimeException('Setup sessions are not private.');
    }
    session_name($cookie);
    if (!session_start([
        'save_handler' => 'files',
        'save_path' => $private.'/sessions',
        'use_cookies' => 1,
        'use_only_cookies' => 1,
        'use_strict_mode' => 1,
        'use_trans_sid' => 0,
        'cookie_secure' => 1,
        'cookie_httponly' => 1,
        'cookie_samesite' => 'Strict',
        'cookie_path' => '/',
        'cookie_domain' => '',
        'cookie_lifetime' => 0,
        'gc_maxlifetime' => 1800,
        'gc_probability' => 1,
        'gc_divisor' => 20,
        'cache_limiter' => '',
    ])) {
        throw new RuntimeException('Setup session is not available.');
    }
    $authorized = ($_SESSION['domain'] ?? null) === $domain && ($_SESSION['expires'] ?? 0) >= time();
    if (!$authorized) {
        $_SESSION = ['csrf' => $_SESSION['csrf'] ?? bin2hex(random_bytes(32)), 'errors' => $_SESSION['errors'] ?? []];
    }

    if ($installation->installed()) {
        if (!$authorized || !($_SESSION['publishing'] ?? false)) {
            http_response_code(404);
            exit;
        }
        // A request interrupted after committing the pointer can still show completion.
        unset($_SESSION['databaseSettings'], $_SESSION['values']);
        @unlink($private.'/setup-code.txt');
        session_write_close();
        renderInstaller(array_replace($view, ['step' => 'complete']));
        exit;
    }
    $codeFile = $private.'/setup-code.txt';
    if (!State::exists($codeFile)) {
        State::write($codeFile, bin2hex(random_bytes(24))."\n");
    }
    $fingerprint = hash('sha256', trim(State::privateFile($codeFile)));
    $authorized = $authorized && hash_equals($fingerprint, $_SESSION['grant'] ?? '');
    if (!$authorized) {
        $_SESSION = ['csrf' => $_SESSION['csrf'], 'errors' => $_SESSION['errors'] ?? []];
    }
    if ($authorized && !$installation->available()) {
        $blocked(409, 'Папка stasis-team занята либо выполняется обновление. Используйте отдельную папку выделенного сайта.');
    }

    $step = $authorized ? ($_SESSION['step'] ?? 'environment') : 'unlock';
    if ($authorized && $installation->ready()) {
        $step = 'account';
    }
    if ($method === 'POST') {
        $action = $post('action');
        if (!hash_equals($_SESSION['csrf'], $post('csrf'))) {
            http_response_code(403);
            renderInstaller(array_replace($view, [
                'csrf' => $_SESSION['csrf'],
                'errors' => ['Срок действия формы истёк. Обновите страницу и повторите.'],
            ]));
            exit;
        }

        $_SESSION['errors'] = [];
        try {
            if ($step === 'unlock' && $action === 'unlock') {
                $window = intdiv(time(), 300);
                $ratePath = $private.'/attempts.json';
                $rate = State::exists($ratePath) ? json_decode(State::privateFile($ratePath), true) : [];
                $attempts = ($rate['window'] ?? -1) === $window ? ($rate['count'] ?? 0) : 0;
                if ($attempts >= 10) {
                    throw new SetupProblem('Слишком много попыток. Дождитесь окончания пяти минут и повторите.');
                }
                if (!hash_equals($fingerprint, hash('sha256', trim($post('code'))))) {
                    State::write($ratePath, json_encode(['window' => $window, 'count' => $attempts + 1], JSON_THROW_ON_ERROR));
                    throw new SetupProblem('Код не подошёл. Скопируйте его из файла в папке сайта.');
                }
                if (!session_regenerate_id(true)) {
                    throw new RuntimeException('Setup session could not be renewed.');
                }
                $nextCode = bin2hex(random_bytes(24));
                State::write($codeFile, $nextCode."\n");
                $_SESSION = ['domain' => $domain, 'expires' => time() + 1800, 'csrf' => bin2hex(random_bytes(32)),
                    'grant' => hash('sha256', $nextCode), 'step' => 'environment'];
            } elseif ($step === 'environment' && $action === 'check') {
                if (!in_array(false, array_column($installation->checks(), 'ok'), true)) {
                    $_SESSION['step'] = 'database';
                }
            } elseif ($step === 'database' && $action === 'database') {
                $input = [];
                foreach (['driver', 'host', 'port', 'database', 'username', 'password'] as $name) {
                    $input[$name] = $post($name);
                }
                unset($_SESSION['databaseSettings']);
                $_SESSION['values'] = array_diff_key($input, ['password' => true]);
                $settings = Database::settings($input);
                Database::connect($settings);
                $_SESSION['databaseSettings'] = $settings;
                $_SESSION['step'] = 'account';
            } elseif ($action === 'back' && in_array($step, ['database', 'account'], true) && !$installation->ready()) {
                unset($_SESSION['databaseSettings']);
                $_SESSION['step'] = $step === 'account' ? 'database' : 'environment';
            } elseif ($step === 'account' && $action === 'install') {
                if ($installation->ready()) {
                    $_SESSION['publishing'] = true;
                    // Publish only after saving the completion session so process interruption is recoverable.
                    session_write_close();
                    $installation->publish($domain);
                } else {
                    $installation->loadAccountRules();
                    $login = trim($post('login'));
                    $email = AccountInput::email($post('email'));
                    $password = $post('password');
                    $_SESSION['values']['login'] = $login;
                    $_SESSION['values']['email'] = $post('email');
                    if (!User::isValidLogin($login)) {
                        $_SESSION['errors']['login'] = 'Укажите логин до 64 символов без пробелов.';
                    }
                    if ($email === null) {
                        $_SESSION['errors']['email'] = 'Укажите действительный адрес электронной почты.';
                    }
                    if (null !== $error = AccountInput::passwordError($password, $post('passwordConfirm'))) {
                        $_SESSION['errors'][$error === 'password_mismatch' ? 'passwordConfirm' : 'password'] =
                            $error === 'password_mismatch' ? 'Пароли не совпадают.' : 'Укажите допустимый пароль.';
                    }
                    if ($_SESSION['errors'] !== []) {
                        $redirect();
                    }
                    $credentials = $_SESSION['databaseSettings'] ?? null;
                    if (!is_array($credentials)) {
                        $_SESSION['step'] = 'database';
                        throw new SetupProblem('Введите параметры подключения заново.');
                    }
                    $_SESSION['publishing'] = true;
                    unset($_SESSION['databaseSettings']);
                    $_SESSION['step'] = 'database';
                    session_write_close();
                    $installation->install($domain, $credentials, $login, $email, $password);
                }
            } else {
                throw new SetupProblem('Шаг мастера уже изменился. Продолжите с текущего экрана.');
            }
        } catch (SetupProblem $problem) {
            if (session_status() !== PHP_SESSION_ACTIVE) {
                session_start();
            }
            $_SESSION['errors'][] = $problem->getMessage();
        } catch (Throwable) {
            if (session_status() !== PHP_SESSION_ACTIVE) {
                session_start();
            }
            $_SESSION['errors'][] = 'Не удалось выполнить шаг. Проверьте права пользователя базы и свободное место на хостинге, затем повторите.';
        }
        $redirect();
    }

    $view['step'] = $step;
    $view['csrf'] = $_SESSION['csrf'];
    $view['values'] = ($_SESSION['values'] ?? []) + $view['values'];
    $view['errors'] = $_SESSION['errors'] ?? [];
    unset($_SESSION['errors']);
    if ($step === 'environment') {
        $view['checks'] = $installation->checks();
    }
    if ($step === 'account' && $installation->ready()) {
        $view['finishing'] = true;
    }
    session_write_close();
    renderInstaller($view);
} catch (Throwable) {
    $blocked(503, 'Мастер временно недоступен. Проверьте права записи в папке stasis-setup и поддержку PHP-сессий на хостинге.');
}
