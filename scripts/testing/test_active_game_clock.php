<?php
declare(strict_types=1);
require dirname(__DIR__, 2).'/server-laravel/app/HeroZero/ActiveGameClock.php';
use HeroZero\ActiveGameClock;

$dir = sys_get_temp_dir().'/hz-clock-'.bin2hex(random_bytes(6));
mkdir($dir);
$read = static fn(): int => json_decode(file_get_contents($dir.'/game_clock.json'), true)['uptime_ns'];
$check = static function (bool $ok, string $message): void {
    if (!$ok) throw new RuntimeException($message);
};
try {
    file_put_contents($dir.'/uptime_accumulated', '42');
    file_put_contents($dir.'/started_at', '9999999999');
    $clock = new ActiveGameClock($dir);
    $clock->sample(1000000000);
    $check($read() === 42000000000, 'Migração contou tempo da data do host');
    $clock->sample(86401000000000);
    $check($read() === 86442000000000, 'Um dia ligado não acumulou um dia');
    $clock = new ActiveGameClock($dir);
    $clock->sample(999999999999999);
    $check($read() === 86442000000000, 'Reinício contou tempo desligado');
    $clock->sample(1000000499999999);
    $check($read() === 86442500000000, 'Fração de segundo perdida');
    file_put_contents($dir.'/started_at', '-9999999999');
    $clock->sample(1000000999999999);
    $check($read() === 86443000000000, 'Data civil interferiu no relógio');
    $clock->sample(0);
    $check($read() === 86443000000000, 'Relógio recuou');

    // Velocidade: cada intervalo real conta x velocidade; mudar não gera saltos.
    $clock = new ActiveGameClock($dir);
    $clock->sample(5000000000, 12.0);
    $check($read() === 86443000000000, 'Primeira amostra com velocidade somou tempo');
    $clock->sample(5250000000, 12.0);
    $check($read() === 86446000000000, 'x12: 250 ms reais não deram 3 s de jogo');
    $clock->sample(6250000000, 1.0);
    $check($read() === 86447000000000, 'Mudança para x1 não respeitou o novo intervalo');
    $clock->sample(7250000000, 0.0);
    $check($read() === 86447000000000, 'x0 não congelou o relógio');
    $clock->sample(8250000000, 0.5);
    $check($read() === 86447500000000, 'x0,5 não deu meio segundo');
    $clock->sample(9250000000, 1000.0);
    $check($read() === 86547500000000, 'Velocidade acima do máximo não foi limitada a x100');
    $check((float)json_decode(file_get_contents($dir.'/game_clock.json'), true)['speed'] === 100.0,
        'Velocidade em vigor não ficou registada');

    $speedFile = $dir.'/'.ActiveGameClock::SPEED_FILE;
    $check(ActiveGameClock::readSpeed($dir) === 1.0, 'Sem ficheiro devia valer x1');
    foreach (['12' => 12.0, " 2,5\n" => 2.5, '0' => 0.0, 'abc' => 1.0, '-3' => 1.0, '101' => 1.0, '' => 1.0]
        as $raw => $expected) {
        file_put_contents($speedFile, (string)$raw);
        $check(ActiveGameClock::readSpeed($dir) === $expected, "clock_speed '$raw' devia valer $expected");
    }
    echo "PASS: migração, 24h ligado, reinício sem tempo offline, frações, data civil isolada e velocidade.\n";
} catch (Throwable $e) {
    fwrite(STDERR, 'FAIL: '.$e->getMessage()."\n");
    exit(1);
} finally {
    foreach (glob($dir.'/*') as $path) unlink($path);
    rmdir($dir);
}
