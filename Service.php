<?php

declare(strict_types=1);

namespace Box\Mod\Domainpricing;

use Box\Mod\Cron\Event\AfterAdminCronRunEvent;
use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\Connection;
use Box\Mod\Domainpricing\Compat\InjectionAwareInterface;
use Box\Mod\Domainpricing\Compat\InformationException;
use Pimple\Container;
use Symfony\Component\EventDispatcher\Attribute\AsEventListener;

require_once __DIR__ . '/CoreCompatibility.php';

final class Service implements InjectionAwareInterface
{
    private const PREVIEW = 'domainpricing_adapter_preview';

    private Container $di;

    public function setDi(Container $di): void
    {
        $this->di = $di;
    }

    public function getDi(): Container
    {
        return $this->di;
    }

    public function getModulePermissions(): array
    {
        return ['manage_settings' => []];
    }

    #[AsEventListener]
    public function runScheduledPricing(AfterAdminCronRunEvent $event): void
    {
        (new Schedule($this->di, $this))->run();
    }

    public static function onAfterAdminCronRun(\Box_Event $event): void
    {
        $di = $event->getDi();
        (new Schedule($di, $di['mod_service']('Domainpricing')))->run();
    }

    public function getRegistrars(bool $includeFields = false): array
    {
        return (new RegistrarPricing($this->di))->accounts($includeFields);
    }

    /** An empty list explicitly requests the full catalogue for TLD Import. */
    public function getTldPricing(int $registrarId, array $tlds = [], bool $includeFields = false): array
    {
        $staff = $this->di['mod_service']('Staff');
        $staff->checkPermissionsAndThrowException('servicedomain', 'manage_tlds');
        $staff->checkPermissionsAndThrowException('servicedomain', 'manage_registrars');

        return (new RegistrarPricing($this->di))->quotes($registrarId, $tlds, includeFields: $includeFields);
    }

    public function getPreview(): ?array
    {
        $preview = $this->di['session']->get(self::PREVIEW);

        return $preview && $preview['expires'] > time() ? $preview : null;
    }

    public function preview(int $registrarId, string $type, float $markup, string $ending): void
    {
        $this->di['session']->delete(self::PREVIEW);
        $plan = $this->buildPlan($registrarId, $type, $markup, $ending);
        $this->di['session']->set(self::PREVIEW, $plan + [
            'id' => bin2hex(random_bytes(16)),
            'expires' => time() + 1800,
        ]);
    }

    private function buildPlan(int $registrarId, string $type, float $markup, string $ending, ?bool $expectedTestMode = null, ?array $selectedTlds = null): array
    {
        Pricing::validateRule($type, $markup, $ending);

        $db = $this->connection();
        $registrar = $db->fetchAssociative('SELECT * FROM tld_registrar WHERE id = ?', [$registrarId]);
        if (!$registrar) {
            throw new InformationException('Choose a registrar account with pricing support.');
        }
        if ($expectedTestMode !== null && (bool) $registrar['test_mode'] !== $expectedTestMode) {
            throw new InformationException('The registrar environment changed. Review and save the automated sync settings again.');
        }

        $configuredTlds = $db->fetchAllAssociative('SELECT * FROM tld WHERE tld_registrar_id = ? AND active = 1 ORDER BY id', [$registrarId]);
        if ($selectedTlds !== null) {
            $configuredTlds = array_filter($configuredTlds, static fn (array $row): bool => ($selectedTlds[$row['id']] ?? null) === $row['tld']);
        }
        $base = $this->getBaseCurrency();
        $pricing = new RegistrarPricing($this->di);
        $tlds = [];
        foreach ($configuredTlds as $row) {
            $tlds[$row['id']] = $pricing->normalize($row['tld']);
        }
        // An empty sync selection must never request a full registrar catalogue.
        $catalogue = $tlds ? $pricing->quotes($registrarId, array_values($tlds), (bool) $registrar['test_mode']) : [];
        $savedTerms = $catalogue ? (new Redemption($db))->readForRegistrar($registrarId, (bool) $registrar['test_mode']) : [];

        $rows = [];
        $rates = [];
        $skipped = [];
        foreach ($configuredTlds as $row) {
            $tld = $tlds[$row['id']];
            $quote = $catalogue[$tld] ?? null;
            if (!$quote || $quote['price_years'] !== 1) {
                $skipped[$tld] = $quote ? 'Multi-year price' : 'No quote';
                continue;
            }
            $code = $quote['currency'];
            $operations = [];
            foreach (Pricing::FIELDS as $field) {
                if (!isset($quote['prices'][$field])) {
                    continue;
                }
                $rates[$code] ??= $this->getExchangeRate($code);
                $cost = $quote['prices'][$field];
                $baseCost = $cost * $rates[$code];
                $new = $field === 'price_transfer' && $baseCost === 0.0
                    ? 0.0
                    : Pricing::calculate($baseCost, $type, $markup, $ending);
                $operations[$field] = ['cost' => $cost, 'base_cost' => $baseCost, 'current' => $row[$field], 'proposed' => $new];
            }
            $terms = $quote['redemption'] ?? null;
            if ($terms !== null) {
                $restorePrice = null;
                if ($terms['restore_cost'] !== null) {
                    $restoreCurrency = $terms['currency'];
                    $rates[$restoreCurrency] ??= $this->getExchangeRate($restoreCurrency);
                    $restorePrice = Pricing::calculate($terms['restore_cost'] * $rates[$restoreCurrency], $type, $markup, $ending);
                }
                $terms += ['tld' => $row['tld'], 'sale_currency' => $base, 'restore_price' => $restorePrice];
            }
            $previousTerms = $savedTerms[$row['id']] ?? null;
            if ($operations || $terms !== null) {
                $rows[$row['id']] = [
                    'tld' => $row['tld'],
                    'currency' => $code,
                    'operations' => $operations,
                    'redemption' => $terms,
                    'previous_redemption' => $previousTerms,
                    'changed' => array_filter($operations, self::hasChanged(...)) !== [] || ($terms !== null && $terms !== $previousTerms),
                ];
            }
        }

        return [
            'registrar_id' => $registrarId,
            'registrar_name' => $registrar['name'],
            'test_mode' => (bool) $registrar['test_mode'],
            'registrar_version' => $this->registrarVersion($registrar),
            'base' => $base,
            'type' => $type,
            'markup' => $markup,
            'ending' => $ending,
            'rates' => $rates,
            'skipped' => $skipped,
            'rows' => $rows,
        ];
    }

    public function runScheduledSync(array $schedule): int
    {
        $plan = $this->buildPlan(
            (int) $schedule['registrar_id'],
            $schedule['type'],
            (float) $schedule['markup'],
            $schedule['ending'],
            (bool) $schedule['test_mode'],
            $schedule['tlds'] ?? null
        );
        if ($plan['skipped']) {
            $this->di['logger']->warning('Scheduled pricing skipped {count} TLDs without one-year quotes for account {id}.', [
                'count' => count($plan['skipped']),
                'id' => $plan['registrar_id'],
            ]);
        }
        $rows = array_filter($plan['rows'], static fn (array $row): bool => $row['changed']);
        if ($rows) {
            $this->writePrices($plan, $rows);
        }

        return count($rows);
    }

    public function getSavedRedemptionTerms(): array
    {
        return (new Redemption($this->connection()))->listCurrent();
    }

    public function apply(string $previewId, array $selected): void
    {
        $preview = $this->getPreview();
        if ($preview === null || !hash_equals($preview['id'], $previewId)) {
            throw new InformationException('Generate a new preview before applying prices.');
        }

        $rows = [];
        foreach ($selected as $id) {
            if ((!is_int($id) && !is_string($id)) || !ctype_digit((string) $id) || !isset($preview['rows'][$id])) {
                throw new InformationException('Choose TLDs from the current preview.');
            }
            $rows[$id] = $preview['rows'][$id];
        }
        if (!$rows) {
            throw new InformationException('Select at least one TLD to update.');
        }
        $this->writePrices($preview, $rows);
        $this->di['session']->delete(self::PREVIEW);
    }

    private function writePrices(array $preview, array $rows): void
    {
        ksort($rows, SORT_NUMERIC);

        $this->connection()->transactional(function (Connection $db) use ($preview, $rows): void {
            $registrar = $db->fetchAssociative('SELECT * FROM tld_registrar WHERE id = ? FOR UPDATE', [$preview['registrar_id']]);
            $codes = array_values(array_unique([$preview['base'], ...array_keys($preview['rates'])]));
            $db->fetchAllAssociative('SELECT code FROM currency WHERE code IN (?) ORDER BY code FOR UPDATE', [$codes], [ArrayParameterType::STRING]);
            if (!$registrar || $this->registrarVersion($registrar) !== $preview['registrar_version'] || $this->getBaseCurrency() !== $preview['base']) {
                throw new InformationException('The registrar or billing currency changed. Generate a new preview.');
            }
            foreach ($preview['rates'] as $code => $rate) {
                if ($this->getExchangeRate($code) !== $rate) {
                    throw new InformationException('The :currency exchange rate changed. Generate a new preview.', [':currency' => $code]);
                }
            }

            $service = $this->di['mod_service']('Servicedomain');
            $redemption = new Redemption($db);
            foreach ($rows as $id => $row) {
                $current = $db->fetchAssociative('SELECT * FROM tld WHERE id = ? FOR UPDATE', [$id]);
                if (!$current || !(bool) $current['active'] || (int) $current['tld_registrar_id'] !== $preview['registrar_id'] || $current['tld'] !== $row['tld']) {
                    throw new InformationException('A selected TLD changed. Generate a new preview.');
                }

                $changes = [];
                foreach ($row['operations'] as $field => $price) {
                    if ($current[$field] !== $price['current']) {
                        throw new InformationException('A selected TLD price changed. Generate a new preview.');
                    }
                    if (self::hasChanged($price)) {
                        $changes[$field] = $price['proposed'];
                    }
                }
                if ($changes) {
                    $model = $service->tldFindOneById($id) ?? throw new InformationException('TLD not found');
                    $service->tldUpdate($model, $changes);
                }
                if (isset($row['redemption'])) {
                    $redemption->write($preview['registrar_id'], $preview['test_mode'], $id, $row['previous_redemption'], $row['redemption']);
                }
            }
        });
    }

    private static function hasChanged(array $price): bool
    {
        return $price['current'] === null || (float) $price['current'] !== $price['proposed'];
    }

    private function getBaseCurrency(): string
    {
        $base = $this->di['mod_service']('Currency')->getCurrencyRepository()->findDefault();
        if ($base === null) {
            throw new InformationException('Configure a default billing currency first.');
        }

        return $base->getCode();
    }

    private function getExchangeRate(string $code): float
    {
        try {
            $rate = $this->di['mod_service']('Currency')->toBaseCurrency($code, 1);
        } catch (\Box\Mod\Domainpricing\Compat\BaseException) {
            throw new InformationException('Configure an exchange rate for the registrar currency :currency.', [':currency' => $code]);
        }
        if (!is_finite($rate) || $rate <= 0) {
            throw new InformationException('Configure a positive exchange rate for :currency.', [':currency' => $code]);
        }

        return $rate;
    }

    private function registrarVersion(#[\SensitiveParameter] array $registrar): string
    {
        return hash('sha256', serialize([$registrar['registrar'], $registrar['test_mode'], $registrar['config']]));
    }

    private function connection(): Connection
    {
        return $this->di['dbal'] ?? $this->di['em']->getConnection();
    }
}
