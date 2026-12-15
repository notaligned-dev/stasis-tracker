<?php

namespace App\Account;

use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\Mailer\Exception\ExceptionInterface;
use Symfony\Component\Mailer\Transport;
use Symfony\Component\Mailer\Transport\Smtp\SmtpTransport;
use Symfony\Component\Mime\Email;

final class AccountMailer
{
    public function __construct(
        #[Autowire('%env(STASIS_SMTP_DSN)%')] private string $dsn,
        #[Autowire('%env(STASIS_MAIL_FROM)%')] private string $sender,
        #[Autowire('%env(STASIS_PUBLIC_URL)%')] private string $publicUrl,
    ) {
    }

    public function isConfigured(): bool
    {
        // Constructing the transport validates the settings without contacting SMTP.
        return null !== $this->configuration();
    }

    public function send(string $email, string $purpose, #[\SensitiveParameter] string $token): bool
    {
        $configuration = $this->configuration();
        if (null === $configuration) {
            return false;
        }
        [$base, $transport] = $configuration;

        $invitation = 'invite' === $purpose;
        $subject = $invitation ? 'Приглашение в Stasis Tracker' : 'Восстановление доступа к Stasis Tracker';
        $action = $invitation ? 'Создать аккаунт' : 'Задать новый пароль';
        $intro = $invitation
            ? 'Вас пригласили в Stasis Tracker. Откройте ссылку, чтобы задать логин и пароль.'
            : 'Мы получили запрос на смену пароля. Откройте ссылку, чтобы задать новый пароль.';
        $help = $invitation
            ? 'Ссылкой можно воспользоваться один раз. Если она больше не действует, попросите оператора прислать новое приглашение.'
            : 'Ссылкой можно воспользоваться один раз. Если она больше не действует, запросите новую через «Забыл пароль» на экране входа.';
        $footer = $invitation
            ? 'Если вы не ожидали приглашения, просто проигнорируйте это письмо.'
            : 'Если вы не запрашивали смену пароля, просто проигнорируйте это письмо.';
        $url = $base.'/#'.$purpose.'='.$token;
        $href = htmlspecialchars($url, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
        try {
            $transport->getStream()->setTimeout(8);
            $message = (new Email())
                ->from(trim($this->sender))
                ->to($email)
                ->subject($subject)
                ->text($intro."\n\n".$action."\n".$url."\n\n".$help."\n\n".$footer)
                ->html('<!doctype html><html lang="ru"><body><p><strong>Stasis Tracker</strong></p><p>'.$intro
                    .'</p><p><a style="display:inline-block;padding:12px 18px;background:#1c6170;color:#fff;border-radius:8px" href="'
                    .$href.'">'.$action.'</a></p><p>'.$help.'</p><p>'.$footer.'</p></body></html>');

            return null !== $transport->send($message);
        } catch (ExceptionInterface|\InvalidArgumentException|\Symfony\Component\Mime\Exception\LogicException) {
            // SMTP errors can contain credentials, addresses and message content.
            return false;
        }
    }

    /** @return array{string, SmtpTransport}|null */
    private function configuration(): ?array
    {
        $base = $this->trustedBase();
        if (null === $base || null === AccountInput::email($this->sender) || !preg_match('~\Asmtps?://[^\s]+\z~', $this->dsn)) {
            return null;
        }
        try {
            $transport = Transport::fromDsn($this->dsn);

            return $transport instanceof SmtpTransport ? [$base, $transport] : null;
        } catch (ExceptionInterface|\InvalidArgumentException) {
            return null;
        }
    }

    private function trustedBase(): ?string
    {
        $parts = parse_url($this->publicUrl);
        if (false === filter_var($this->publicUrl, FILTER_VALIDATE_URL) || !isset($parts['scheme'], $parts['host'])
            || isset($parts['user']) || isset($parts['pass']) || isset($parts['query']) || isset($parts['fragment'])
            || !in_array($parts['path'] ?? '', ['', '/'], true)) {
            return null;
        }
        $loopback = in_array($parts['host'], ['127.0.0.1', 'localhost', '[::1]'], true);
        if ('https' !== $parts['scheme'] && (!$loopback || 'http' !== $parts['scheme'])) {
            return null;
        }

        return rtrim($this->publicUrl, '/');
    }
}

