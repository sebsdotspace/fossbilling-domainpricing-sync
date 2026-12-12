<?php

declare(strict_types=1);

namespace Box\Mod\Domainpricing\Provider;

interface PriceProvider
{
    /**
     * Return standard costs in FOSSBilling’s pricing model keyed by TLD. Omit unsupported operations.
     * Redemption terms may include a restore cost and timing, with null for unknown facts.
     *
     * @param list<string> $tlds Configured TLDs for which detailed terms are needed
     * @return array<string, array{
     *     currency: string,
     *     prices: array<string, float>,
     *     registration?: array{has_epp_code: ?bool, period_create: ?string},
     *     redemption?: array{currency: string, restore_cost: ?float, renewal_grace_days: ?int, redemption_days: ?int},
     * }>
     */
    public function getPrices(#[\SensitiveParameter] array $configuration, bool $testMode, array $tlds = []): array;
}
