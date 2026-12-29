<?php
require dirname(__DIR__).'/app/whatsapp.php';

$cases = [
    ['Goall roanlaod score 995', 'its a Goal ronaldoooo score', true],
    ['BREAKING: Ronaldo scores a goal for Madrid tonight', 'Ronaldo scored the goal for Madrid tonight!', true],
    ['Manchester United win against Chelsea 2-0 tonight', 'Liverpool United win at home 3-1 tonight', false],
    ['Big goal', 'Big goal!', false],
];

foreach ($cases as [$left, $right, $expected]) {
    $actual = whatsapp_texts_are_near_duplicate($left, $right);
    if ($actual !== $expected) {
        fwrite(STDERR, 'Near-duplicate test failed for: '.$left.' / '.$right.PHP_EOL);
        exit(1);
    }
}

echo count($cases)." WhatsApp deduplication checks passed.".PHP_EOL;
