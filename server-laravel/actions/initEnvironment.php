<?php
declare(strict_types=1);

use HeroZero\Live;
use HeroZero\Replay;

return function (array $params): array {
    // A captura traz server_id "br30" (servidor oficial): ver Live::SERVER_ID.
    return Live::localServerConfig(Replay::data('initEnvironment'));
};
