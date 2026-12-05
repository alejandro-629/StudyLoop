<?php

declare(strict_types=1);

use StudyLoop\Scheduler\Grade;
use StudyLoop\Scheduler\ReviewState;
use StudyLoop\Scheduler\Sm2;

it('documents the ease change of every grade as Sm2 computes it', function (): void {
    $doc = (string) file_get_contents(dirname(__DIR__, 3).'/docs/learning-science/scheduling-math.md');
    preg_match('/<!-- ease-changes:start -->(.*)<!-- ease-changes:end -->/s', $doc, $block);
    preg_match_all('/^\| (\d) \| ([+−])(\d)\.(\d\d) \|$/mu', $block[1] ?? '', $rows, PREG_SET_ORDER);

    $documented = [];
    foreach ($rows as [, $grade, $sign, $units, $hundredths]) {
        $documented[(int) $grade] = ($sign === '−' ? -1 : 1) * ((int) $units * 100 + (int) $hundredths);
    }

    $start = ReviewState::INITIAL_EASE_HUNDREDTHS;
    $computed = [];
    foreach (Grade::cases() as $grade) {
        $computed[$grade->value] = Sm2::nextEase($start, $grade) - $start;
    }

    krsort($computed);
    expect($documented)->toBe($computed);
});
