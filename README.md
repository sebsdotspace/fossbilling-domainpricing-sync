# Domain Pricing Sync for FOSSBilling

Copy `modules/Domainpricing` from this repository into your FOSSBilling `modules/` directory and activate **Domain Pricing Sync** in Extensions. Open its page under **Extensions → Domain Pricing Sync**. Staff need permission to manage TLDs and registrars.

Select a configured registrar, choose gross margin, cost-based markup or fixed markup, and choose an upward rounding option. Gross margin is the profit as a percentage of the sale price. For example, a £9 cost at 25% gross margin gives a £12 sale price before rounding. The preview shows the exchange rate and converted cost used in the calculation. Select the TLDs to update and apply the selection. The preview expires after 30 minutes. Generate a fresh preview after editing prices, changing an exchange rate or changing the registrar configuration.

The module updates registration, renewal and transfer prices for active TLDs assigned to the selected registrar. It uses FOSSBilling's exchange rates and stores prices in the default billing currency. Fixed markup and rounding are applied in that currency. Netim uses the registrar's configured live or test account over HTTPS and requires PHP SOAP. The provider uses standard rates where available and skips missing or non-positive fees.

## Scope of price changes

Price sync writes only the shared TLD sale prices. Changes to prices on existing customer orders or invoices belong in a separate add-on.

FOSSBilling sends renewals to the registrar assigned to each individual domain. When FOSSBilling calculates a renewal price from the TLD catalogue, it uses the shared TLD sale price even if the domain is held at a different registrar. The sync uses costs from the registrar assigned to the TLD.

ResellerClub, NetEarthOne, Resell.biz and ResellerID share the LogicBoxes provider. It uses the configured reseller ID, API key and live or test mode. It obtains the cost currency from the parent reseller's selling currency and reads one-year fees for recognised TLD product keys. Unmapped TLDs and operations without a positive one-year fee are skipped.

Additional registrars can implement `Provider/PriceProvider.php` and register their provider in `Service::PROVIDERS`. Return costs in the currency quoted by the registrar, using FOSSBilling's first-year registration, per-year renewal and flat transfer price model. Map minimum-period quotes to that model before returning prices.

## Automated sync

Open **Automated sync** from the Domain Pricing Sync page. Select the registrar accounts to sync and set a common pricing rule and daily start time. The start time uses FOSSBilling's configured timezone. Staff also need the module's **Manage settings** permission. You can preview and apply prices manually at any time.

The existing FOSSBilling cron runs the sync once per local date on its first pass at or after the chosen start time. Each run fetches fresh registrar costs and uses the current FOSSBilling exchange rates for all active TLDs assigned to the selected accounts, including newly added TLDs. The settings page shows the last result for each account. A failure on one account is logged and the other accounts still run. If a registrar switches between test and live, review and save the schedule again. A previous schedule with explicit TLD selections keeps its existing scope until you save the new registrar-level settings.

## Redemption terms

Manual and automated sync save redemption terms in the add-on's extension metadata, scoped to the registrar account, live or test environment and TLD. Open **Redemption terms** to see the saved values. Netim supplies the standard renewal grace in days after expiry and the redemption window in days after deletion, plus the restore cost and its currency. LogicBoxes supplies the restore cost but leaves the timing unknown. An explicit zero-day redemption window means restoration is unavailable.

The restore sale price uses the sync's usual exchange rate, markup and rounding. It is a TLD-level restore price. The renewal workflow will need to calculate any invoice surcharge from the actual domain quote and apply the one-day buffer against the actual registrar deadline. Catalogue import, invoice changes and executing domain restores are outside this add-on's scope.

For the future renewal add-on, if the registrar supplies a positive restore price but neither a renewal grace period nor a redemption window, use the domain's expiry date as the first day the redemption surcharge applies. Keep both unknown timing values in the synced data. An explicit indication that restoration is unavailable, or a missing restore price, prevents this fallback. Add the surcharge as a separate line to the existing unpaid renewal invoice.

Run the local tests from the repository root with `php modules/Domainpricing/tests/run.php /path/to/fossbilling`.
