# Domain Pricing Sync for FOSSBilling

**Compatibility:** This module requires PHP 8.3 or later and a FOSSBilling build with the reorganised `FOSSBilling\Core` namespaces. FOSSBilling 0.8.9 and earlier are unsupported, even if the installer allows activation.

**Before release**, update both provisional fields in `manifest.json` to match the first confirmed compatible release. Legacy installers use `minimum_fossbilling_version` (currently `0.8.10`) and newer installers also check `requires.fossbilling` (currently `>0.8.9`). Check that it includes the core changes this module depends on, including `TldFieldDefinitions`.

Copy the module files from this repository into your FOSSBilling `modules/` directory and activate **Domain Pricing Sync** in Extensions. Open its page under **Extensions → Domain Pricing Sync**. Staff need permission to manage TLDs and registrars.

Select a configured registrar, choose gross margin, cost-based markup or fixed markup, and choose an upward rounding option. Gross margin is the profit as a percentage of the sale price. For example, a £9 cost at 25% gross margin gives a £12 sale price before rounding. The preview shows the exchange rate and converted cost used in the calculation. Select the TLDs to update and apply the selection. The preview expires after 30 minutes. Generate a fresh preview after editing prices, changing an exchange rate or changing the registrar configuration.

The module updates registration, renewal and transfer prices for active TLDs assigned to the selected registrar. It uses FOSSBilling's exchange rates and stores prices in the default billing currency. Fixed markup and rounding are applied in that currency. Manual and scheduled sync support any configured registrar adapter with a public `getTldPricing(array $tlds = [])` method. Discovery loads the adapters without fetching prices. Existing schedules keep their account IDs. If an adapter loses pricing support, that account reports a failure and other accounts continue.

## Scope of price changes

Price sync writes only the shared TLD sale prices. Changes to prices on existing customer orders or invoices belong in a separate add-on.

FOSSBilling sends renewals to the registrar assigned to each individual domain. When FOSSBilling calculates a renewal price from the TLD catalogue, it uses the shared TLD sale price even if the domain is held at a different registrar. The sync uses costs from the registrar assigned to the TLD.

Sync requests only the active TLDs assigned to each account. Missing quotes and multi-year totals are skipped and reported in the preview or cron log. A missing price leaves that operation unchanged. A free transfer remains free.

## Registrar plugin requirements

Pricing alone requires only `public function getTldPricing(array $tlds = []): array`. To support TLD Import as well, declare `public function getTldPricing(array $tlds = [], bool $includeFields = false): array` to the registrar adapter. Use the account’s configured credentials and live or test environment.

- `getTldPricing()` returns the full catalogue.
- Pricing sync passes only the suffix list and leaves `$includeFields` at its default of `false`. Skip field downloads, storage and conversion in this case. TLD Import requests fields with `true` for both discovery and review. The service ignores unsolicited field definitions and field diagnostics during pricing sync.
- `getTldPricing(['.com', '.co.uk'])` returns only the requested extensions, including any available registration and redemption details.

Key the result by lowercase, dot-prefixed suffix. Use Punycode for internationalised names. Each entry must include the three-letter currency code, the number of years covered by the quote and the registrar’s costs before markup or currency conversion.

```php
return [
    '.example' => [
        'currency' => 'EUR',
        'price_years' => 1,
        'prices' => [
            'price_registration' => 12.50,
            'price_renew' => 13.00,
            'price_transfer' => 0.00,
        ],
    ],
];
```

Use `0.00` for a free operation and `null` for an unavailable cost. If the registrar quotes a multi-year total, set `price_years` to the actual term.

When available, include these optional sections in each quote.

- `registration` — `years` (the exact list of permitted registration periods), `require_transfer_code` (true for required, false otherwise. Missing and null values default to false) and `additional_fields` (FOSSBilling registrant field definitions). Optional registration metadata includes `additional_fields_blocked` (boolean preventing import when definitions are unsafe or unavailable) and `missing_translations` (list of field names requiring review).
- `redemption` — `currency`, `renewal_grace_days`, `grace_cost`, `redemption_days` and `restore_cost`.

## Automated sync

Open **Automated sync** from the Domain Pricing Sync page. Select the registrar accounts to sync and set a common pricing rule and daily start time. The start time uses FOSSBilling's configured timezone. Staff also need the module's **Manage settings** permission. You can preview and apply prices manually at any time.

The existing FOSSBilling cron runs the sync once per local date on its first pass at or after the chosen start time. Each run fetches fresh registrar costs and uses the current FOSSBilling exchange rates for all active TLDs assigned to the selected accounts, including newly added TLDs. The settings page shows the last result for each account. A failure on one account is logged and the other accounts still run. If a registrar switches between test and live, review and save the schedule again. A previous schedule with explicit TLD selections keeps its existing scope until you save the new registrar-level settings.

## Redemption terms

Manual and automated sync save redemption terms in the add-on's extension metadata, scoped to the registrar account, live or test environment and TLD. Open **Redemption terms** to see the saved values. Available fees and timings depend on the registrar adapter. An explicit zero-day redemption window means restoration is unavailable.

The restore sale price uses the sync's usual exchange rate, markup and rounding. It is a TLD-level restore price. The renewal workflow will need to calculate any invoice surcharge from the actual domain quote and apply the one-day buffer against the actual registrar deadline. Catalogue import, invoice changes and executing domain restores are outside this add-on's scope.

For the future renewal add-on, if the registrar supplies a positive restore price but neither a renewal grace period nor a redemption window, use the domain's expiry date as the first day the redemption surcharge applies. Keep both unknown timing values in the synced data. An explicit indication that restoration is unavailable, or a missing restore price, prevents this fallback. Add the surcharge as a separate line to the existing unpaid renewal invoice.

Run the local tests from the repository root with `php modules/Domainpricing/tests/run.php /path/to/fossbilling`.
