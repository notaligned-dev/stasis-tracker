<?php

declare(strict_types=1);

require __DIR__.'/../installer/state.php';

use Stasis\Installer\State;

function expect(bool $condition, string $message): void
{
    if (!$condition) {
        throw new RuntimeException($message);
    }
}

expect(State::domain('TRACKER.Example.com') === 'tracker.example.com', 'Canonical domain');
foreach (['', 'tracker.example.com:443', 'tracker.example.com/other', 'tracker..example', '-tracker.example', "a\r\nb", 'tracker.example,evil.example'] as $host) {
    expect(State::domain($host) === null, 'Invalid domain accepted');
}

$directory = sys_get_temp_dir().'/stasis-install-test-'.bin2hex(random_bytes(6));
mkdir($directory, 0700);
try {
    $file = $directory.'/code';
    State::write($file, "first\n");
    State::write($file, "new\n");
    expect(file_get_contents($file) === "new\n", 'Atomic state replacement');
    $public = $directory.'/public';
    State::publish($public, 'known public content');
    State::publish($public, 'known public content');
    try {
        State::publish($public, 'conflicting content');
        throw new LogicException('A conflict was accepted.');
    } catch (RuntimeException) {
        expect(file_get_contents($public) === 'known public content', 'Existing public file was changed');
    }

    $lock = State::lock($directory.'/setup.lock');
    expect(is_resource($lock), 'Acquire installation lock');
    expect(State::lock($directory.'/setup.lock') === false, 'Reject concurrent request');
    fclose($lock);
    $lock = State::lock($directory.'/setup.lock');
    expect(is_resource($lock), 'Release installation lock after request');
    fclose($lock);
} finally {
    foreach (glob($directory.'/*') as $file) {
        unlink($file);
    }
    rmdir($directory);
}
echo "Installer state checks passed.\n";
