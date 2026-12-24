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

$wheelParticipants = [
    ['user_id' => 12, 'display_name' => 'Alice Example', 'ticket_count' => 2],
    ['user_id' => 34, 'display_name' => 'Bob Example', 'ticket_count' => 3],
];
$entries = LotteryDrawService::expandEntries($wheelParticipants);
expectDraw(count($entries) === 5, 'La roue doit contenir exactement un segment par ticket.');
expectDraw(array_column($entries, 'display_name') === [
    'Alice Example', 'Alice Example', 'Bob Example', 'Bob Example', 'Bob Example',
], 'La roue doit répéter chaque nom selon son nombre de tickets.');
expectDraw($entries[0]['user_id'] === 12 && $entries[2]['user_id'] === 34, 'Chaque segment doit rester lié au compte du ticket correspondant.');

for ($segment = 0; $segment < count($entries); ++$segment) {
    $rotation = LotteryDrawService::targetRotationDegrees(count($entries), $segment);
    $pointerAngle = fmod($rotation + (($segment + 0.5) * (360 / count($entries))), 360);
    expectDraw(min($pointerAngle, 360 - $pointerAngle) < 0.000001, 'La roue doit arrêter le centre du segment gagnant sous le pointeur.');
}

echo "OK : tirage pondéré, segments répétés par ticket et arrêt déterministe sur le segment gagnant.\n";
