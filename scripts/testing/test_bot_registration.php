<?php
declare(strict_types=1);

require dirname(__DIR__, 2).'/server-laravel/vendor/autoload.php';
require_once dirname(__DIR__, 2).'/server-laravel/app/HeroZero/Protocol.php';
$app = require dirname(__DIR__, 2).'/server-laravel/bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();

use HeroZero\Db;
use HeroZero\Router;

$pdo = Db::pdo();
$email = 'bot_registration_test_'.bin2hex(random_bytes(6)).'@example.invalid';
$name = 'BotTeste'.bin2hex(random_bytes(4));
try {
    $pdo->beginTransaction();
    $result = Router::dispatch('registerBotAccount', [
        'action' => 'registerBotAccount', 'email' => $email,
        'password' => '123456', 'name' => $name, 'gender' => 'm',
    ]);
    $userId = (int)($result['user']['id'] ?? 0);
    $charId = (int)($result['character']['id'] ?? 0);
    if ($userId <= 0 || $charId <= 0 || ($result['character']['name'] ?? '') !== $name) {
        throw new RuntimeException('Registo não devolveu conta e personagem com nome');
    }
    if ((int)Db::value('SELECT COUNT(*) FROM `character` WHERE id = ? AND user_id = ? AND name = ?',
        [$charId, $userId, $name]) !== 1) {
        throw new RuntimeException('Personagem não foi criada na transação');
    }
    // Inscrição nos torneios semanais ativos (XP, habilidades e PvP), com a base
    // de criação: sem isto os bots só entravam no ciclo seguinte.
    $active = array_map('intval', Db::column('SELECT id FROM tournaments WHERE type IS NOT NULL AND status = 1'));
    if ($active === []) throw new RuntimeException('Sem torneios ativos para verificar a inscrição');
    $snaps = Db::rows('SELECT tournament_id, xp_start, stat_base_start FROM tournament_snapshots WHERE character_id = ?', [$charId]);
    $enrolled = array_map('intval', array_column($snaps, 'tournament_id'));
    sort($active); sort($enrolled);
    if ($enrolled !== $active) {
        throw new RuntimeException('Inscrição nos torneios ativos em falta: '.json_encode(['ativos' => $active, 'inscrito' => $enrolled]));
    }
    $statBase = (int)Db::value('SELECT stat_base_stamina + stat_base_strength + stat_base_critical_rating + stat_base_dodge_rating FROM `character` WHERE id = ?', [$charId]);
    foreach ($snaps as $snap) {
        if ((int)$snap['xp_start'] !== 0 || (int)$snap['stat_base_start'] !== $statBase) {
            throw new RuntimeException('Base do torneio diferente dos valores de criação: '.json_encode($snap));
        }
    }
    try {
        Router::dispatch('registerBotAccount', [
            'action' => 'registerBotAccount', 'email' => $email,
            'password' => '123456', 'name' => $name, 'gender' => 'm',
        ]);
        throw new RuntimeException('Aceitou email duplicado');
    } catch (HeroZero\GameError $e) {
        if ($e->getMessage() !== 'errRegisterEmailAlreadyExists') throw $e;
    }
    $pdo->rollBack();
    if (Db::value('SELECT id FROM `user` WHERE email = ?', [$email]) !== null) {
        throw new RuntimeException('Rollback deixou a conta de teste na BD');
    }
    echo "PASS MySQL: registo atómico, nome presente, inscrição nos torneios ativos com base de criação, email duplicado rejeitado e rollback.\n";
} catch (Throwable $e) {
    if ($pdo->inTransaction()) $pdo->rollBack();
    fwrite(STDERR, 'FAIL: '.$e->getMessage()."\n");
    exit(1);
}
