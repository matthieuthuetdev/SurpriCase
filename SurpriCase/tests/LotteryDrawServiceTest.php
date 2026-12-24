<?php

declare(strict_types=1);

use App\Service\LotteryDrawService;

require dirname(__DIR__).'/vendor/autoload.php';

function expectDraw(bool $condition, string $message): void
{
    if (!$condition) throw new RuntimeException($message);
}

$participants = [
    ['user_id' => 12, 'ticket_count' => 2],
    ['user_id' => 34, 'ticket_count' => 3],
    ['user_id' => 56, 'ticket_count' => 1],
];

expectDraw(LotteryDrawService::selectWinnerId($participants, 1) === 12, 'Le premier ticket doit appartenir au premier participant.');
expectDraw(LotteryDrawService::selectWinnerId($participants, 2) === 12, 'Les deux tickets du premier participant doivent donner deux chances.');
expectDraw(LotteryDrawService::selectWinnerId($participants, 3) === 34, 'Le tirage doit passer au participant suivant après ses deux tickets.');
expectDraw(LotteryDrawService::selectWinnerId($participants, 5) === 34, 'Les trois tickets du deuxième participant doivent être comptés.');
expectDraw(LotteryDrawService::selectWinnerId($participants, 6) === 56, 'Le dernier ticket doit appartenir au troisième participant.');

$threw = false;
try {
    LotteryDrawService::selectWinnerId($participants, 7);
} catch (InvalidArgumentException) {
    $threw = true;
}
expectDraw($threw, 'Un rang dépassant le nombre de tickets doit être refusé.');

echo "OK : le tirage pondéré sélectionne chaque participant en fonction de ses tickets et refuse un rang impossible.\n";
