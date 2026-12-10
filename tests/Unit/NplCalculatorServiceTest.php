<?php

use App\Services\NplCalculatorService;

/**
 * A whole month of No-Pay Leave must cost exactly that month's salary.
 *
 * The daily rate is rounded to sen, so rate x days used to drift a few sen
 * off the salary: RM 1,700 over 30 days charged RM 1,700.10.
 */
it('charges exactly the monthly salary for a full month of NPL', function (int $year, int $month, int $days) {
    $row = (new NplCalculatorService)->calculateMonth(1700, $year, $month, $days);

    expect($row['days_in_month'])->toBe($days)
        ->and($row['amount'])->toBe(1700.0);
})->with([
    '30-day month (was 1,700.10)' => [2026, 11, 30],
    '31-day month (was 1,700.04)' => [2026, 12, 31],
    'February (was 1,699.88)' => [2026, 2, 28],
    'leap February (was 1,699.98)' => [2028, 2, 29],
]);

it('never charges more than the monthly salary', function () {
    // The server guard allows up to 31 days whatever the month's length.
    $row = (new NplCalculatorService)->calculateMonth(1700, 2026, 11, 31);

    expect($row['amount'])->toBe(1700.0);
});

it('keeps rounded rate x days for part of a month', function () {
    $calculator = new NplCalculatorService;

    expect($calculator->calculateMonth(1700, 2026, 11, 15)['amount'])->toBe(850.05)
        ->and($calculator->calculateMonth(1700, 2026, 11, 29)['amount'])->toBe(1643.43)
        ->and($calculator->calculateMonth(1700, 2026, 11, 1)['daily_rate'])->toBe(56.67);
});

it('totals a multi-month transaction from the capped rows', function () {
    $result = (new NplCalculatorService)->calculate(1700, [
        '2026-11' => 30,
        '2026-12' => 2,
    ]);

    // 1,700.00 for November + 54.84 x 2 for December.
    expect($result['total_amount'])->toBe(1809.68)
        ->and($result['total_days'])->toBe(32.0);
});
