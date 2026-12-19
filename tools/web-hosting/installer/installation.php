<?php

declare(strict_types=1);

namespace Stasis\Installer;

use App\Account\AccountStore;
use App\Entity\User;
use App\Kernel;
use RuntimeException;
use Symfony\Bundle\FrameworkBundle\Console\Application;
use Symfony\Component\Console\Input\ArrayInput;
use Symfony\Component\Console\Output\NullOutput;
use Symfony\Component\Dotenv\Dotenv;
use Symfony\Component\PasswordHasher\Hasher\PasswordHasherFactory;
use Symfony\Component\PasswordHasher\Hasher\UserPasswordHasher;
use Throwable;

final class Installation
{
    private readonly string $root;
    private readonly string $shared;

    public function __construct(private string $web, private string $setup)
    {
        $this->root = dirname($web).'/stasis-team';
        $this->shared = $this->root.'/shared';
    }

    public function installed(): bool
    {
        return State::exists($this->shared.'/current-release') || State::exists($this->root.'/current')
            || State::exists($this->setup.'/private/finished');
    }

    private function owned(): bool
    {
        $id = $this->setup.'/private/claim';
        return is_file($id) && !is_link($this->root) && !is_link($this->shared)
            && State::matches($this->shared.'/web-setup', State::privateFile($id));
    }

    public function available(): bool
    {
        if ($this->installed()) {
            return false;
        }
        if (!State::exists($this->root)) {
            return true;
        }

        return $this->owned() && !State::exists($this->shared.'/maintenance')
            && (!State::exists($this->shared.'/confirmed-release') || $this->ready());
    }

    public function ready(): bool
    {
        return $this->owned() && is_file($this->shared.'/setup-ready');
    }

    public function checks(): array
    {
        $extensions = array_filter(['ctype', 'iconv', 'mbstring', 'pdo', 'session', 'xml'], static fn ($name) => !extension_loaded($name));
        $public = $this->publicAvailable();
        $archive = $this->ready() || is_file($this->setup.'/package/REVISION') || $this->preparedRelease() !== null;

        return [
            ['label' => 'PHP 8.5', 'ok' => PHP_VERSION_ID >= 80500 && PHP_VERSION_ID < 80600,
                'hint' => 'Выберите PHP 8.5 для этого сайта в панели хостинга.'],
            ['label' => 'Расширения PHP', 'ok' => [] === $extensions,
                'hint' => [] === $extensions ? '' : 'Включите в панели: '.implode(', ', $extensions).'.'],
            ['label' => 'Драйвер PDO для базы', 'ok' => extension_loaded('pdo_mysql') || extension_loaded('pdo_pgsql'),
                'hint' => 'Включите pdo_mysql для MySQL или pdo_pgsql для PostgreSQL.'],
            ['label' => 'Публичный и приватный каталоги', 'ok' => $public && $this->available(),
                'hint' => 'Распакуйте ZIP в папку выделенного сайта с физическим public_html. Проверьте права записи и отсутствие посторонних файлов.'],
            ['label' => 'Готовый дистрибутив', 'ok' => $archive,
                'hint' => 'Проверьте, что файловый менеджер распаковал все файлы ZIP.'],
        ];
    }

    private function publicAvailable(): bool
    {
        $public = @stat($this->web);
        $private = @stat($this->setup);
        if (!$public || !$private || $public['dev'] !== $private['dev'] || !is_writable($this->web)
            || !is_writable(dirname($this->web))) {
            return false;
        }
        $allowed = $this->ready() ? [State::ENTRY, 'assets', 'index.php', '.htaccess'] : [State::ENTRY];

        return [] === array_diff(scandir($this->web) ?: ['?'], [...$allowed, '.', '..']);
    }

    private function preparedRelease(): ?string
    {
        if (!$this->owned() || !is_file($this->shared.'/setup-release')) {
            return null;
        }
        $release = trim(State::privateFile($this->shared.'/setup-release'));

        return preg_match('~\Areleases/[0-9a-f]{40}\z~D', $release) ? $release : null;
    }

    public function loadAccountRules(): void
    {
        $this->assertEnvironment();
        $release = $this->prepare();
        require_once $this->root.'/'.$release.'/vendor/autoload.php';
    }

    private function prepare(): string
    {
        if (!$this->owned()) {
            // mkdir refuses even an existing empty directory. Only this wizard can claim the layout.
            $id = bin2hex(random_bytes(32))."\n";
            State::write($this->setup.'/private/claim', $id);
            if (!@mkdir($this->root, 0700)) {
                throw new SetupProblem('Соседняя папка stasis-team уже существует. Используйте отдельную папку сайта.');
            }
            State::directory($this->shared);
            State::write($this->shared.'/web-setup', $id);
        }

        foreach (['shared/sessions', 'releases', 'incoming', 'backups'] as $directory) {
            State::directory($this->root.'/'.$directory);
        }
        $public = stat($this->web);
        State::write($this->shared.'/installation', "stasis-team\n");
        State::write($this->shared.'/physical-web', $public['dev'].':'.$public['ino']."\n");
        if (!State::exists($this->shared.'/requests.lock')) {
            State::write($this->shared.'/requests.lock', '');
        }
        $release = $this->preparedRelease();
        if (null === $release) {
            $revision = trim((string) file_get_contents($this->setup.'/package/REVISION'));
            if (!preg_match('/\A[0-9a-f]{40}\z/D', $revision)) {
                throw new SetupProblem('Архив повреждён. Проверьте контрольную сумму ZIP и распакуйте его заново.');
            }
            $release = 'releases/'.$revision;
            State::write($this->shared.'/setup-release', $release."\n");
        }
        $path = $this->root.'/'.$release;
        if (!is_dir($path) && !rename($this->setup.'/package', $path)) {
            throw new SetupProblem('Не удалось разместить выпуск. Проверьте диск и права записи, затем повторите.');
        }
        if (realpath($path) !== $path || !State::matches($path.'/REVISION', basename($release)."\n")) {
            throw new RuntimeException('Invalid staged release.');
        }

        return $release;
    }

    public function install(string $domain, #[\SensitiveParameter] array $settings, string $login, string $email, #[\SensitiveParameter] string $password): void
    {
        $this->assertEnvironment();
        $this->probePublication();
        $release = $this->prepare();
        $deploymentGuard = $this->deploymentLock();
        [$databaseGuard, $version] = Database::connect($settings, lock: true);
        try {
            $settings += [
                Database::versionKey($settings['STASIS_DB_DRIVER']) => $version,
                'APP_SECRET' => bin2hex(random_bytes(32)),
                'STASIS_HOST' => $domain,
                'STASIS_SMTP_DSN' => '',
                'STASIS_MAIL_FROM' => '',
            ];
            $package = $this->root.'/'.$release;
            require_once $package.'/hosting.php';
            require_once $package.'/vendor/autoload.php';

            $env = '';
            foreach ($settings as $key => $value) {
                $env .= $key.'="'.addcslashes($value, "\\\"$")."\"\n";
            }
            if ((new Dotenv())->parse($env) !== $settings) {
                throw new SetupProblem('Пароль базы содержит символы, которые нельзя сохранить. Измените пароль в панели и повторите.');
            }

            State::write($this->shared.'/.env.local', $env);
            State::write($this->shared.'/database-driver', $settings['STASIS_DB_DRIVER']."\n");
            (new Dotenv())->populate(stasisSettings(), overrideExistingVars: true);
            $kernel = new Kernel('prod', false);
            $kernel->boot();

            // Use the same command and migration paths as an SSH deployment, in this PHP process.
            $console = new Application($kernel);
            $console->setAutoExit(false);
            $console->setCatchExceptions(false);
            $input = new ArrayInput(['command' => 'doctrine:migrations:migrate', '--no-interaction' => true]);
            $input->setInteractive(false);
            $level = ob_get_level();
            ob_start();
            try {
                if (0 !== $console->run($input, new NullOutput())) {
                    throw new RuntimeException('Migration did not complete.');
                }
                $connection = $kernel->getContainer()->get('doctrine')->getConnection();
                $store = new AccountStore($connection);
                $hasher = new UserPasswordHasher(new PasswordHasherFactory([User::class => ['algorithm' => 'auto']]));
                if ($store->createAccount($login, $hasher->hashPassword(new User($login), $password), $email) !== null
                    || (int) $connection->fetchOne('SELECT COUNT(*) FROM app_user') !== 1) {
                    throw new RuntimeException('Initial account could not be created.');
                }
            } catch (Throwable) {
                throw new SetupProblem('Не удалось подготовить схему или создать аккаунт. Проверьте права пользователя БД. Если в базе появились таблицы, выберите новую пустую базу.');
            } finally {
                while (ob_get_level() > $level) {
                    ob_end_clean();
                }
                $kernel->shutdown();
            }

            State::write($this->shared.'/setup-ready', $domain."\n");
            $this->publishLocked($domain);
        } finally {
            unset($databaseGuard);
            fclose($deploymentGuard);
        }
    }

    private function deploymentLock(): mixed
    {
        $guard = State::lock($this->shared.'/deploy.lock');
        if ($guard === false) {
            throw new SetupProblem('Выполняется другое развёртывание. Повторите после его завершения.');
        }

        return $guard;
    }

    private function probePublication(): void
    {
        $name = '.stasis-write-'.bin2hex(random_bytes(12));
        try {
            State::publish($this->web.'/'.$name, 'stasis');
            if (!unlink($this->web.'/'.$name)) {
                throw new RuntimeException('Unable to remove the publication probe.');
            }
        } catch (Throwable) {
            throw new SetupProblem('Веб-PHP не может создавать и удалять файлы в public_html. Исправьте права и повторите.');
        }
    }

    private function assertEnvironment(): void
    {
        foreach ($this->checks() as $check) {
            if (!$check['ok']) {
                throw new SetupProblem($check['hint']);
            }
        }
    }

    public function publish(string $domain): void
    {
        $guard = $this->deploymentLock();
        try {
            $this->publishLocked($domain);
        } finally {
            fclose($guard);
        }
    }

    private function publishLocked(string $domain): void
    {
        if (!$this->available() || !$this->ready() || !$this->publicAvailable()
            || !State::matches($this->shared.'/setup-ready', $domain."\n")) {
            throw new SetupProblem('Не удалось завершить установку. Проверьте домен, файлы и права записи в папке сайта.');
        }
        $release = $this->preparedRelease();
        if (null === $release) {
            throw new RuntimeException('Missing staged release.');
        }
        $package = $this->root.'/'.$release;
        State::directory($this->web.'/assets', 0755);

        $assets = glob($package.'/public/assets/*');
        if (!$assets) {
            throw new RuntimeException('Built frontend is missing.');
        }
        try {
            foreach ($assets as $asset) {
                State::publish($this->web.'/assets/'.basename($asset), (string) file_get_contents($asset));
            }
            State::publish($this->web.'/index.php', str_replace('@STASIS_INSTALLATION@', 'stasis-team',
                (string) file_get_contents($package.'/web-gateway.php')));
            $entry = (string) file_get_contents($package.'/installer-entry.php');
            $rules = (string) file_get_contents($package.'/installer.htaccess');
            if ($rules === '' || $entry === '' || !State::matches($this->web.'/'.State::ENTRY, $entry)) {
                throw new RuntimeException('The installer entry or rewrite rules differ from the package.');
            }
            State::publish($this->web.'/.htaccess', $rules);
            State::write($this->shared.'/installer-entry', $entry);
            State::write($this->shared.'/installer-rules', $rules);
        } catch (Throwable) {
            throw new SetupProblem('Схема и аккаунт готовы. Проверьте права записи и посторонние файлы в public_html, затем повторите завершение.');
        }
        State::write($this->shared.'/confirmed-release', $release."\n");
        // This is the final commit. The installer will only show completion after this file exists.
        State::write($this->shared.'/current-release', $release."\n");
        State::write($this->setup.'/private/finished', "installed\n");
        @unlink($this->setup.'/private/setup-code.txt');
    }
}
