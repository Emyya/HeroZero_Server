<?php
declare(strict_types=1);
namespace HeroZero;

/**
 * Checkpoints de uptime; nunca calcula diferenças com a data civil do host.
 *
 * O uptime gravado é tempo de jogo: cada intervalo real é multiplicado pela
 * velocidade em vigor nesse intervalo. Mudar a velocidade só afeta o tempo
 * futuro, sem saltos para trás nem para a frente.
 */
final class ActiveGameClock
{
    public const SPEED_FILE = 'clock_speed';
    public const MAX_SPEED = 100.0;

    private int $uptimeNs;
    private ?int $previousNs = null;

    public function __construct(private string $directory)
    {
        $state = json_decode((string)@file_get_contents($directory.'/game_clock.json'), true);
        $this->uptimeNs = max(0, (int)($state['uptime_ns'] ??
            (max(0, (int)@file_get_contents($directory.'/uptime_accumulated')) * 1000000000)));
    }

    /**
     * Velocidade configurada em `.run/clock_speed` (1 por omissão).
     * Aceita 0 (relógio parado) até MAX_SPEED; valores inválidos valem 1.
     */
    public static function readSpeed(string $directory): float
    {
        $raw = @file_get_contents($directory.'/'.self::SPEED_FILE);
        if ($raw === false) return 1.0;
        $raw = trim(str_replace(',', '.', $raw));
        if ($raw === '' || !is_numeric($raw)) return 1.0;
        $speed = (float)$raw;
        return ($speed >= 0.0 && $speed <= self::MAX_SPEED) ? $speed : 1.0;
    }

    public function sample(int $monotonicNs, float $speed = 1.0): void
    {
        $speed = max(0.0, min(self::MAX_SPEED, $speed));
        if ($this->previousNs !== null) {
            $this->uptimeNs += (int)round(max(0, $monotonicNs - $this->previousNs) * $speed);
        }
        $this->previousNs = $monotonicNs;
        $this->write('game_clock.json', json_encode(['version' => 1,
            'uptime_ns' => $this->uptimeNs, 'speed' => $speed], JSON_THROW_ON_ERROR));
        // Compatibilidade com leitores antigos; started_at deixa de ser usado.
        $this->write('uptime_accumulated', (string)intdiv($this->uptimeNs, 1000000000));
    }

    private function write(string $name, string $content): void
    {
        $path = $this->directory.'/'.$name;
        $temp = $path.'.'.getmypid().'.tmp';
        if (file_put_contents($temp, $content) === false || !rename($temp, $path)) {
            throw new \RuntimeException('Não foi possível gravar o relógio do jogo.');
        }
    }
}
