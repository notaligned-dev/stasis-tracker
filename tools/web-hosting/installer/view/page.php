<?php

declare(strict_types=1);

function renderInstaller(array $view): void
{
    $steps = [
        'unlock' => ['Код установки', 'Введите код установки'],
        'environment' => ['Хостинг', 'Проверка хостинга'],
        'database' => ['База данных', 'Подключите базу данных'],
        'account' => ['Учётная запись', 'Создайте первую учётную запись'],
        'installing' => ['Установка', 'Устанавливаем Stasis Tracker'],
        'complete' => ['Готово', 'Stasis Tracker готов'],
    ];
    $step = $view['step'] ?? 'blocked';
    $finishing = $step === 'account' && ($view['finishing'] ?? false);
    $current = array_search($finishing ? 'installing' : $step, array_keys($steps), true);
    $title = $finishing ? 'Завершите установку' : ($steps[$step][1] ?? 'Установка недоступна');
    $errors = $view['errors'] ?? [];
    $checks = $step === 'environment' ? ($view['checks'] ?? []) : [];
    $ready = $checks !== [] && !in_array(false, array_column($checks, 'ok'), true);
    $values = $view['values'] ?? [];
    $driver = ($values['driver'] ?? '') === 'pgsql' ? 'pgsql' : 'mysql';
    $appUrl = (string) ($view['appUrl'] ?? '/');
    if (!preg_match('~\A(?:/(?![/\\\\])|https?://[^/\\\\\s]+)~i', $appUrl) || preg_match('/[\\\\\x00-\x20]/', $appUrl)) {
        $appUrl = '/';
    }

    $escape = static fn ($value): string => htmlspecialchars((string) $value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    $nonce = empty($view['nonce']) ? '' : ' nonce="'.$escape($view['nonce']).'"';
    $csrf = $escape($view['csrf'] ?? '');
    $fieldNames = match ($step) {
        'unlock' => ['code'],
        'database' => ['driver', 'host', 'port', 'database', 'username', 'password'],
        'account' => ['login', 'email', 'password', 'passwordConfirm'],
        default => [],
    };
    $generalErrors = array_diff_key($errors, array_flip($fieldNames));
    $fieldStatus = static function (string $name, string $hint) use ($errors): string {
        $ids = $hint === '' && $name !== 'port' ? [] : [$name.'-hint'];
        if (isset($errors[$name])) {
            $ids[] = $name.'-error';
        }

        return ($ids === [] ? '' : ' aria-describedby="'.implode(' ', $ids).'"')
            .(isset($errors[$name]) ? ' aria-invalid="true"' : '');
    };
    $fieldDetails = static function (string $name, string $hint) use ($errors, $escape): void {
        if ($hint !== '') {
            echo '<p class="hint" id="'.$name.'-hint">'.$escape($hint).'</p>';
        }
        if (isset($errors[$name])) {
            echo '<p class="field-error" id="'.$name.'-error">'.$escape($errors[$name]).'</p>';
        }
    };
    $field = static function (
        string $name,
        string $label,
        string $type = 'text',
        string $attributes = '',
        string $hint = '',
    ) use ($escape, $values, $fieldDetails, $fieldStatus): void {
        $value = $type === 'password' ? '' : ' value="'.$escape($values[$name] ?? '').'"';
        echo '<div class="field"><label for="'.$name.'">'.$label.'</label>'
            .'<input id="'.$name.'" name="'.$name.'" type="'.$type.'"'.($name === 'port' ? '' : ' required').$value.$attributes.$fieldStatus($name, $hint).'>';
        $fieldDetails($name, $hint);
        echo '</div>';
    };
    $hidden = static function (string $action) use ($csrf): void {
        echo '<input type="hidden" name="csrf" value="'.$csrf.'">'
            .'<input type="hidden" name="action" value="'.$action.'">';
    };
    ?>
<!doctype html>
<html lang="ru">
<head>
  <meta charset="utf-8">
  <meta name="viewport" content="width=device-width, initial-scale=1">
  <meta name="robots" content="noindex, nofollow">
  <title><?= $escape($title) ?> · Stasis Tracker</title>
  <style<?= $nonce ?>><?php readfile(__DIR__.'/installer.css'); ?></style>
</head>
<body>
  <header class="topbar">
    <div class="topbar-inner">
      <div class="brand">
        <svg viewBox="0 0 32 32" width="32" height="32" aria-hidden="true">
          <rect width="32" height="32" rx="8" />
          <path d="M10 10v12m6-12v12m6-12v8" stroke-width="2.6" stroke-linecap="round" />
        </svg>
        <span>Stasis Tracker</span>
      </div>
      <span class="topbar-label">Мастер установки</span>
    </div>
  </header>
  <main class="layout<?= $current === false ? ' layout-single' : '' ?>">
    <?php if ($current !== false): ?>
      <nav class="progress" aria-label="Шаги установки">
        <ol role="list">
          <?php foreach (array_keys($steps) as $index => $key): ?>
            <li class="<?= $index < $current ? 'done' : ($index === $current ? 'current' : 'upcoming') ?>"<?= $index === $current ? ' aria-current="step"' : '' ?><?= $key === 'installing' ? ' data-install-step' : '' ?>>
              <span class="marker" aria-hidden="true"><?= $index < $current ? '✓' : $index + 1 ?></span>
              <span><?= $steps[$key][0] ?></span>
              <?php if ($index < $current): ?><span class="visually-hidden"> (пройден)</span><?php endif; ?>
            </li>
          <?php endforeach; ?>
        </ol>
      </nav>
    <?php endif; ?>
    <div class="card">
      <?php if ($step === 'account'): ?>
        <section id="installing" aria-labelledby="installing-title" hidden>
          <div class="spinner" aria-hidden="true"></div>
          <h1 id="installing-title" tabindex="-1"><?= $steps['installing'][1] ?></h1>
          <p>Подготавливаем настройки, создаём таблицы и учётную запись. Оставьте страницу открытой до завершения.</p>
        </section>
      <?php endif; ?>
      <section id="step-content" aria-labelledby="step-title">
        <?php if ($step === 'complete'): ?><span class="outcome" aria-hidden="true">✓</span><?php endif; ?>
        <h1 id="step-title"><?= $escape($title) ?></h1>
        <?php if ($errors !== []): ?>
          <div class="alert" role="alert" tabindex="-1" data-error-summary>
            <?php if ($generalErrors === []): ?>
              <p>Исправьте ошибки в отмеченных полях.</p>
            <?php else: ?>
              <?php foreach ($generalErrors as $error): ?><p><?= $escape($error) ?></p><?php endforeach; ?>
            <?php endif; ?>
          </div>
        <?php endif; ?>

        <?php if ($step === 'unlock'): ?>
          <p>В файловом менеджере хостинга откройте папку сайта. Скопируйте код из указанного файла и вставьте его в поле ниже.</p>
          <code><?= $escape($view['codePath'] ?? '') ?></code>
          <form method="post">
            <?php $hidden('unlock'); ?>
            <?php $field('code', 'Одноразовый код', 'password', ' autocomplete="one-time-code" spellcheck="false"'); ?>
            <div class="actions"><button type="submit">Продолжить</button></div>
          </form>
        <?php elseif ($step === 'environment'): ?>
          <p><?= $ready
              ? 'Хостинг готов. На следующем шаге укажите параметры базы данных.'
              : 'Исправьте отмеченные настройки в панели хостинга, затем повторите проверку.' ?></p>
          <?php if ($checks !== []): ?>
            <ul class="checks" role="list">
              <?php foreach ($checks as $check): ?>
                <li>
                  <span class="check-icon <?= $check['ok'] ? 'passed' : 'failed' ?>" aria-hidden="true"><?= $check['ok'] ? '✓' : '!' ?></span>
                  <div>
                    <strong><?= $escape($check['label']) ?></strong>
                    <span class="visually-hidden"><?= $check['ok'] ? ' — готово' : ' — требуется исправление' ?></span>
                    <?php if (!$check['ok'] && $check['hint'] !== ''): ?><p class="hint"><?= $escape($check['hint']) ?></p><?php endif; ?>
                  </div>
                </li>
              <?php endforeach; ?>
            </ul>
          <?php endif; ?>
          <form method="post">
            <?php $hidden('check'); ?>
            <div class="actions"><button type="submit"><?= $ready ? 'Продолжить' : 'Повторить проверку' ?></button></div>
          </form>
        <?php elseif ($step === 'database'): ?>
          <p>Укажите параметры пустой базы из панели хостинга. Мастер проверит подключение и убедится, что база пуста.</p>
          <form method="post" id="database-form" autocomplete="off">
            <?php $hidden('database'); ?>
            <div class="field">
              <label for="driver">Тип базы данных</label>
              <select name="driver" id="driver"<?= $fieldStatus('driver', '') ?>>
                <option value="mysql"<?= $driver === 'mysql' ? ' selected' : '' ?>>MySQL 8.4</option>
                <option value="pgsql"<?= $driver === 'pgsql' ? ' selected' : '' ?>>PostgreSQL 17</option>
              </select>
              <?php $fieldDetails('driver', ''); ?>
            </div>
            <div class="host-fields">
              <?php $field('host', 'Сервер базы данных', 'text', ' autocapitalize="none" spellcheck="false"'); ?>
              <?php $field('port', 'Порт', 'number', ' min="1" max="65535" inputmode="numeric"'); ?>
            </div>
            <p class="hint" id="port-hint">Оставьте поле пустым для порта по умолчанию: 3306 для MySQL или 5432 для PostgreSQL.</p>
            <?php $field('database', 'Имя базы данных', 'text', ' autocapitalize="none" spellcheck="false"'); ?>
            <?php $field('username', 'Пользователь базы данных', 'text', ' autocapitalize="none" spellcheck="false"'); ?>
            <?php $field('password', 'Пароль пользователя базы данных', 'password', ' autocomplete="off"'); ?>
            <div class="actions">
              <button type="submit" class="secondary" form="back-form">Назад</button>
              <button type="submit">Проверить и продолжить</button>
            </div>
          </form>
        <?php elseif ($finishing): ?>
          <p>База данных и первая учётная запись готовы. Завершите настройку сайта, чтобы открыть трекер.</p>
          <form method="post" id="account-form">
            <?php $hidden('install'); ?>
            <div class="actions"><button type="submit">Завершить установку</button></div>
          </form>
        <?php elseif ($step === 'account'): ?>
          <p>Эти данные понадобятся для входа в трекер. Отправку почты можно настроить после установки.</p>
          <form method="post" id="account-form">
            <?php $hidden('install'); ?>
            <?php $field('login', 'Логин', 'text', ' autocomplete="username" autocapitalize="none" spellcheck="false"', 'До 64 символов, без пробелов.'); ?>
            <?php $field('email', 'Электронная почта', 'email', ' autocomplete="email" autocapitalize="none" spellcheck="false" maxlength="254"'); ?>
            <?php $field('password', 'Пароль', 'password', ' autocomplete="new-password"'); ?>
            <?php $field('passwordConfirm', 'Повторите пароль', 'password', ' autocomplete="new-password"'); ?>
            <div class="actions">
              <button type="submit" class="secondary" form="back-form">Назад</button>
              <button type="submit">Установить трекер</button>
            </div>
          </form>
        <?php elseif ($step === 'complete'): ?>
          <p>Установка завершена. Войдите в трекер с логином и паролем, которые указали при установке.</p>
          <div class="actions"><a class="button" href="<?= $escape($appUrl) ?>">Открыть трекер</a></div>
        <?php else: ?>
          <?php if ($generalErrors === []): ?><p>Откройте адрес сайта заново, чтобы проверить, доступна ли установка.</p><?php endif; ?>
          <div class="actions"><a class="button secondary" href="./">Открыть сайт снова</a></div>
        <?php endif; ?>
      </section>
      <?php if ($step === 'database' || ($step === 'account' && !$finishing)): ?>
        <form method="post" id="back-form"><?php $hidden('back'); ?></form>
      <?php endif; ?>
    </div>
  </main>
  <script<?= $nonce ?>><?php readfile(__DIR__.'/installer.js'); ?></script>
</body>
</html>
    <?php
}
