<?php
declare(strict_types=1);

/**
 * action: getDuelOpponents
 * `character` do jogador vem do banco; `opponents` sao as contas reais (user_id <> 0).
 */

use HeroZero\Character;
use HeroZero\Replay;

return function (array $params): array {
    $data    = Replay::data('getDuelOpponents');
    $tplOpp  = $data['opponents'][0] ?? [];
    try {
        $char = Character::loadByUser((int)($params['user_id'] ?? 0));
        if (isset($data['character'])) $data['character'] = $char->overlayCharacter($data['character']);
        $data['opponents'] = Character::duelOpponents($char->id(), $tplOpp);
        // O modelo capturado traz server_id "br30"; os adversários são deste servidor.
        foreach ($data['opponents'] as &$opponent) {
            if (is_array($opponent) && array_key_exists('server_id', $opponent)) {
                $opponent['server_id'] = \HeroZero\Live::SERVER_ID;
            }
        }
        unset($opponent);
    } catch (\HeroZero\GameError $e) {
        // sem personagem -> mantem template.
    }
    return $data;
};
