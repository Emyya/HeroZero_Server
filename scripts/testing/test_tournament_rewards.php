<?php
declare(strict_types=1);
// Integração MySQL: herói opcional; todas as alterações são revertidas.
require dirname(__DIR__, 2).'/server-laravel/vendor/autoload.php';
require_once dirname(__DIR__, 2).'/server-laravel/app/HeroZero/Protocol.php';
$app = require dirname(__DIR__, 2).'/server-laravel/bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();
use HeroZero\{Db, Character, GameError, Tournament, Season, GameTime};
function checkReward(bool $ok, string $label): void {
    if (!$ok) throw new RuntimeException($label);
    echo "OK: $label\n";
}
$name = $argv[1] ?? null;
$hero = $name === null ? Db::row('SELECT c.id, c.user_id FROM `character` c JOIN `user` u ON u.id=c.user_id WHERE c.id=(SELECT MIN(c2.id) FROM `character` c2 WHERE c2.user_id=c.user_id) ORDER BY c.id LIMIT 1')
    : Db::row('SELECT id, user_id FROM `character` WHERE name = ?', [$name]);
if (!$hero) throw new RuntimeException('Herói não encontrado.');
$tid = (int)Db::value('SELECT id FROM tournaments ORDER BY id DESC LIMIT 1');
if (!$tid) throw new RuntimeException('Sem torneio existente para o teste.');
$pdo = Db::pdo();
$connection = Illuminate\Support\Facades\DB::connection();
$connection->setPdo($pdo); $connection->setReadPdo($pdo);
$pdo->beginTransaction();
try {
    $cid = (int)$hero['id']; $uid = (int)$hero['user_id'];
    Db::exec('UPDATE tournament_rewards SET claimed = 1 WHERE character_id = ?', [$cid]);
    Db::exec('UPDATE `character` SET pending_tournament_rewards = 1 WHERE id = ?', [$cid]);
    $local = [1 => ['rank'=>1,'value'=>123,'donuts'=>75,'stat_points'=>10],
        2 => ['rank'=>1,'value'=>45,'stat_points'=>40],
        4 => ['rank'=>1,'value'=>14,'xp_percentage'=>50]];
    Db::exec('INSERT INTO tournament_rewards (tournament_id, character_id, week, rewards, claimed) VALUES (?, ?, 202640, ?, 0)', [$tid,$cid,json_encode($local)]);
    $rid = (int)$pdo->lastInsertId();
    $get = require dirname(__DIR__,2).'/server-laravel/actions/getTournamentRewards.php';
    $claim = require dirname(__DIR__,2).'/server-laravel/actions/claimTournamentRewards.php';
    $params = ['user_id'=>$uid];
    Season::ensureProgress($cid);
    Db::exec('UPDATE season_progress SET status=2, season_points=0, ts_start=?, ts_end=? WHERE character_id=?',[GameTime::now()-86400,GameTime::now()+60*86400,$cid]);
    $first = $get($params); $rewards = json_decode($first['tournament_rewards']['rewards'],true);
    checkReward($rewards[1]['reward']['type']===1 && $rewards[1]['reward']['amount']===75 && $rewards[1]['reward']['type_2']===3 && $rewards[1]['reward']['amount_2']===10, 'contrato donuts + atributos');
    checkReward($rewards[2]['reward']['type']===3 && $rewards[2]['reward']['amount']===40, 'contrato atributos');
    $xp = $rewards[4]['xp_amount'];
    checkReward($xp>0 && $rewards[4]['reward']['type']===4 && $rewards[4]['reward']['amount']===$xp, 'XP absoluto apresentado');
    checkReward($rewards['season_reward']['amount']===60, 'pré-visualização 30 XP + 30 habilidades para o passe');
    checkReward($get($params)===$first, 'reabrir preserva prémios');
    $shifted = Tournament::displayRewards($rewards, 2);
    checkReward($shifted[4]['xp_amount']===$xp, 'nível diferente não altera XP já apresentado');
    $before = Db::row('SELECT xp, stat_points_available FROM `character` WHERE id = ?',[$cid]);
    $coins = (int)Db::value('SELECT premium_currency FROM `user` WHERE id = ?',[$uid]);
    $response = $claim($params);
    checkReward((int)Db::value('SELECT premium_currency FROM `user` WHERE id = ?',[$uid])===$coins+75, 'donuts creditados');
    checkReward((int)Db::value('SELECT stat_points_available FROM `character` WHERE id = ?',[$cid])===(int)$before['stat_points_available']+50, 'atributos dos dois torneios creditados');
    checkReward((int)Db::value('SELECT xp FROM `character` WHERE id = ?',[$cid])===(int)$before['xp']+$xp, 'XP creditado igual ao mostrado');
    checkReward((int)Db::value('SELECT season_points FROM season_progress WHERE character_id=?',[$cid])===60 && (int)$response['season_progress']['season_points']===60, 'pontos creditados e progresso atualizado na resposta');
    checkReward((int)$response['character']['pending_tournament_rewards']===0 && (int)Db::value('SELECT claimed FROM tournament_rewards WHERE id = ?',[$rid])===1, 'resgate marcado e resposta atualizada');
    try { $claim($params); throw new RuntimeException('Segundo resgate aceite.'); }
    catch (GameError $e) { echo "OK: segundo resgate rejeitado\n"; }
    checkReward((int)Db::value('SELECT premium_currency FROM `user` WHERE id = ?',[$uid])===$coins+75 && (int)Db::value('SELECT season_points FROM season_progress WHERE character_id=?',[$cid])===60, 'sem duplicação de prémios ou pontos do passe');
    $progress=Season::ensureProgress($cid);$end=GameTime::now()+3600;
    foreach([1,2] as $type) foreach([0=>0,1=>30,3=>30,4=>20,10=>20,11=>10,100=>10,101=>0] as $rank=>$expected) {
        $award=Tournament::seasonReward([$type=>['rank'=>$rank]],$progress,$end);
        checkReward($award['amount']===$expected, "passe tipo $type posição $rank");
    }
    checkReward(Tournament::seasonReward([4=>['rank'=>1]],$progress,$end)['amount']===0, 'PvP sem pontos de passe');
    checkReward(Tournament::seasonReward([1=>['rank'=>1]],$progress,(int)$progress['ts_end'])['amount']===0, 'torneio que termina após temporada não concede pontos');
    $inactive=$progress;$inactive['status']=1;
    checkReward(Tournament::seasonReward([1=>['rank'=>1]],$inactive,$end)['amount']===0, 'temporada inativa não concede pontos');
    // Caixas de recompensa por posição (limites iguais aos do cliente).
    foreach ([[1,1,'surprise_box_xp_tournament_big_1'],[1,2,'surprise_box_xp_tournament_small_1'],[1,5,'surprise_box_xp_tournament_small_1'],[1,6,''],[1,0,''],
        [2,1,''],[4,1,'surprise_box_global_pvp_big_1'],[4,10,'surprise_box_global_pvp_big_1'],[4,11,'surprise_box_global_pvp_small_1'],
        [4,100,'surprise_box_global_pvp_small_1'],[4,101,'']] as [$key,$rank,$box])
        checkReward(Tournament::boxIdentifier($key,$rank)===$box, "caixa tipo $key posição $rank");
    $boxLocal = [1 => ['rank'=>1,'value'=>9,'donuts'=>75,'stat_points'=>10], 4 => ['rank'=>11,'value'=>3,'xp_percentage'=>45]];
    // Chave única (torneio, herói): limpa os registos de teste anteriores (revertido no fim).
    Db::exec('DELETE FROM tournament_rewards WHERE character_id = ? AND tournament_id = ?', [$cid,$tid]);
    Db::exec('UPDATE `character` SET pending_tournament_rewards = 1 WHERE id = ?', [$cid]);
    Db::exec('INSERT INTO tournament_rewards (tournament_id, character_id, week, rewards, claimed) VALUES (?, ?, 202641, ?, 0)', [$tid,$cid,json_encode($boxLocal)]);
    $boxRid = (int)$pdo->lastInsertId();
    $itemsBefore = (int)Db::value('SELECT COUNT(*) FROM items WHERE character_id = ?', [$cid]);
    $res = $get($params); $boxRewards = json_decode($res['tournament_rewards']['rewards'], true);
    $big = (int)($boxRewards[1]['reward']['item'] ?? 0); $small = (int)($boxRewards[4]['reward']['item'] ?? 0);
    checkReward($big>0 && $small>0 && $big!==$small, 'leitura cria uma caixa por torneio e expõe reward.item');
    checkReward((int)Db::value('SELECT COUNT(*) FROM items WHERE character_id = ?', [$cid])===$itemsBefore+2, 'leitura cria exatamente 2 itens');
    checkReward(in_array($big, array_map('intval', array_column($res['items'], 'id')), true), 'item resolvível em items da resposta');
    checkReward($get($params)===$res && (int)Db::value('SELECT COUNT(*) FROM items WHERE character_id = ?', [$cid])===$itemsBefore+2, 'reabrir não duplica caixas');
    foreach ([$big, $small] as $id) { try { Tournament::assertItemsAvailable($cid, [$id]); throw new RuntimeException('Caixa pendente utilizável.'); } catch (GameError $e) {} }
    echo "OK: caixas pendentes bloqueadas para venda/uso\n";
    // Mochila cheia: reverte tudo e mantém o registo por resgatar.
    $inv = Db::row('SELECT * FROM inventory WHERE character_id = ?', [$cid]); $saved = [];
    foreach ($inv as $f=>$v) if (str_starts_with($f,'bag_item') && str_ends_with($f,'_id')) { $saved[$f]=$v; Db::exec("UPDATE inventory SET `$f`=? WHERE character_id=?", [(int)Db::value('SELECT MIN(id) FROM items WHERE character_id=?',[$cid]), $cid]); }
    $coinsBox = (int)Db::value('SELECT premium_currency FROM `user` WHERE id = ?',[$uid]);
    try { $claim($params); throw new RuntimeException('Resgate aceite com mochila cheia.'); }
    catch (GameError $e) { checkReward($e->getMessage()==='errInventoryNoEmptySlot', 'mochila cheia rejeita com errInventoryNoEmptySlot'); }
    checkReward((int)Db::value('SELECT claimed FROM tournament_rewards WHERE id = ?',[$boxRid])===0 && (int)Db::value('SELECT premium_currency FROM `user` WHERE id = ?',[$uid])===$coinsBox, 'mochila cheia não paga nem marca resgate');
    foreach ($saved as $f=>$v) Db::exec("UPDATE inventory SET `$f`=? WHERE character_id=?", [$v, $cid]);
    $free = 0; $inv = Db::row('SELECT * FROM inventory WHERE character_id = ?', [$cid]);
    foreach ($inv as $f=>$v) if (str_starts_with($f,'bag_item') && str_ends_with($f,'_id') && (int)$v===0) $free++;
    checkReward($free>=2, 'mochila com pelo menos 2 espaços livres para o teste');
    $claimRes = $claim($params);
    $bag = Db::row('SELECT * FROM inventory WHERE character_id = ?', [$cid]);
    checkReward(in_array($big, array_map('intval', $bag), true) && in_array($small, array_map('intval', $bag), true), 'resgate coloca as duas caixas na mochila');
    checkReward((int)Db::value('SELECT claimed FROM tournament_rewards WHERE id = ?',[$boxRid])===1 && isset($claimRes['inventory'], $claimRes['items']), 'resgate marcado e resposta com inventário/itens');
    Tournament::assertItemsAvailable($cid, [$big, $small]);
    echo "OK: depois do resgate as caixas ficam utilizáveis\n";
    // discard_item elimina só a caixa e mantém os restantes prémios.
    Db::exec('DELETE FROM tournament_rewards WHERE character_id = ? AND tournament_id = ?', [$cid,$tid]);
    Db::exec('UPDATE `character` SET pending_tournament_rewards = 1 WHERE id = ?', [$cid]);
    Db::exec('INSERT INTO tournament_rewards (tournament_id, character_id, week, rewards, claimed) VALUES (?, ?, 202642, ?, 0)', [$tid,$cid,json_encode([1=>['rank'=>2,'value'=>9,'donuts'=>60,'stat_points'=>7]])]);
    $d = json_decode($get($params)['tournament_rewards']['rewards'], true); $dItem = (int)$d[1]['reward']['item'];
    $coinsD = (int)Db::value('SELECT premium_currency FROM `user` WHERE id = ?',[$uid]);
    $claim($params + ['discard_item'=>'true']);
    checkReward(!Db::row('SELECT id FROM items WHERE id = ?',[$dItem]) && (int)Db::value('SELECT premium_currency FROM `user` WHERE id = ?',[$uid])===$coinsD+60, 'discard_item elimina a caixa e paga o resto');
} finally { if ($pdo->inTransaction()) $pdo->rollBack(); }
echo "PASS: integração MySQL com rollback.\n";
