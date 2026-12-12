<?php

declare(strict_types=1);

use Box\Mod\Domainpricing\Provider\Netim;

require_once dirname(__DIR__, 2) . '/Provider/PriceProvider.php';
require_once dirname(__DIR__, 2) . '/Provider/Netim.php';

test('Netim exposes registration settings alongside unchanged redemption terms', function (array $fields, ?bool $epp, ?string $period): void {
    $details = (object) ($fields + [
        'FeeCurrency' => 'EUR',
        'Fee4Restore' => 55.50,
        'DelaiRenewAfterExpiration' => 5,
        'DelaiRestoreAfterDelete' => 30,
    ]);
    $terms = Netim::tldTerms($details);

    expect($terms['registration'])->toBe(['has_epp_code' => $epp, 'period_create' => $period])
        ->and($terms['redemption'])->toBe(Netim::redemptionTerms($details))
        ->and($terms['redemption']['restore_cost'])->toBe(55.50);
})->with([
    'range and discrete years' => [['HasEppCode' => 1, 'PeriodCreate' => '1-5;10'], true, '1-5;10'],
    'no transfer code' => [['HasEppCode' => '0', 'PeriodCreate' => '2'], false, '2'],
    'missing properties' => [[], null, null],
    'invalid properties' => [['HasEppCode' => 'unknown', 'PeriodCreate' => []], null, null],
]);
