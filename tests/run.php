<?php

declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    exit;
}

$fossbilling = $argv[1] ?? dirname(__DIR__, 3);
define('PATH_CONFIG', $fossbilling . '/config-sample.php');
define('DEBUG', false);

require $fossbilling . '/vendor/autoload.php';
require dirname(__DIR__) . '/Pricing.php';
require dirname(__DIR__) . '/Provider/PriceProvider.php';
require dirname(__DIR__) . '/Provider/Netim.php';
require dirname(__DIR__) . '/Provider/LogicBoxes.php';
require dirname(__DIR__) . '/RegistrarPricing.php';
require dirname(__DIR__) . '/Service.php';
require dirname(__DIR__) . '/Schedule.php';
require dirname(__DIR__) . '/Redemption.php';

use Box\Mod\Domainpricing\Pricing;
use Box\Mod\Domainpricing\Provider\LogicBoxes;
use Box\Mod\Domainpricing\Provider\Netim;
use Box\Mod\Domainpricing\Schedule;
use Box\Mod\Domainpricing\Service;
use Doctrine\DBAL\Connection;
use Box\Mod\Domainpricing\Compat\InformationException;
use Box\Mod\Servicedomain\Entity\Tld;
use Box\Mod\Servicedomain\Entity\TldRegistrar;
use Pimple\Container;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;

function expect(bool $result, string $description): void
{
    if (!$result) {
        throw new RuntimeException($description);
    }
}

expect(Pricing::calculate(9.37, 'percent', 0, '95') === 9.95, 'Round up to .95.');
expect(Pricing::calculate(9.96, 'fixed', 0, '95') === 10.95, 'Roll into the next unit.');
expect(Pricing::calculate(8.25, 'percent', 20, 'cent') === 9.9, 'Apply percentage markup before rounding.');
expect(Pricing::calculate(9, 'margin', 25, 'cent') === 12.0, 'Gross margin is a percentage of the sale price.');
expect(Pricing::calculate(9, 'margin', 25, '95') === 12.95, 'Apply rounding after calculating gross margin.');
try {
    Pricing::calculate(9, 'margin', 100, 'cent');
    throw new RuntimeException('A 100% gross margin was accepted.');
} catch (InformationException) {
    // A positive cost has no finite sale price at 100% gross margin.
}

$timezone = new DateTimeZone('Europe/London');
expect(!Schedule::isDue(new DateTimeImmutable('2026-12-09 03:59', $timezone), '04:00', null), 'Wait for the scheduled start.');
expect(Schedule::isDue(new DateTimeImmutable('2026-12-09 04:15', $timezone), '04:00', '2026-12-08'), 'Run on the first cron pass after the start.');
expect(!Schedule::isDue(new DateTimeImmutable('2026-12-09 04:30', $timezone), '04:00', '2026-12-09'), 'Attempt the sync only once per local date.');
expect(Schedule::isDue(new DateTimeImmutable('2026-12-09 06:00', $timezone), '04:00', null), 'Allow a delayed cron run after 06:00.');
expect(Schedule::isDue(new DateTimeImmutable('2026-12-09 23:45', $timezone), '23:45', null), 'Allow a late evening start.');
expect(Pricing::calculate(8.25, 'fixed', 0.57, '50') === 9.5, 'Apply fixed markup before rounding.');
expect(Pricing::calculate(8.951, 'fixed', 0, '95') === 9.95, 'Rounding never falls below the price.');
expect(Pricing::calculate(8, 'fixed', 0, '00') === 8.0, 'Keep a price already at the chosen ending.');

$catalogue = Netim::normalise([(object) [
    'tld' => '.CO.UK',
    'StandardFee4Registration' => 10,
    'Fee4Registration' => 3,
    'StandardFee4Renewal' => 0,
    'Fee4Renewal' => 8.5,
    'Fee4Transfer' => -1,
]]);
expect($catalogue === ['co.uk' => [
    'currency' => 'EUR',
    'prices' => ['price_registration' => 10.0, 'price_renew' => 8.5],
]], 'Use standard EUR fees, normalise multi-label TLDs and skip unsupported operations.');

$ukTerms = Netim::redemptionTerms((object) [
    'FeeCurrency' => 'EUR', 'Fee4Restore' => 0,
    'DelaiRenewAfterExpiration' => 90, 'DelaiRestoreAfterDelete' => 0,
]);
expect($ukTerms === ['currency' => 'EUR', 'restore_cost' => null, 'renewal_grace_days' => 90, 'redemption_days' => 0], 'Keep standard .co.uk renewal grace separate from unavailable restoration.');
$comTerms = Netim::redemptionTerms((object) [
    'FeeCurrency' => 'EUR', 'Fee4Restore' => 55.50,
    'DelaiRenewAfterExpiration' => 30, 'DelaiRestoreAfterDelete' => 30,
]);
expect($comTerms['restore_cost'] === 55.50 && $comTerms['redemption_days'] === 30, 'Read restore costs and days from Netim TLD details.');

$mockHttp = new MockHttpClient([
    new MockResponse('{"parentsellingcurrencysymbol":"CHF","sellingcurrencysymbol":"USD"}'),
    new MockResponse('{"domcno":{"addnewdomain":{"1":"10.42"},"renewdomain":{"2":"20"},"addtransferdomain":{"1":"0"},"restoredomain":{"1":"60"}},"thirdleveldotuk":{"renewdomain":{"1":"8.15"}}}'),
]);
$logicBoxes = new LogicBoxes($mockHttp);
$catalogue = $logicBoxes->getPrices(['userid' => '12', 'api-key' => 'test-key'], true);
expect($catalogue['com']['currency'] === 'CHF' && $catalogue['com']['prices'] === ['price_registration' => 10.42], 'Use the cost currency and skip zero or multi-year fees.');
expect($catalogue['com']['redemption']['restore_cost'] === 60.0 && $catalogue['com']['redemption']['redemption_days'] === null, 'Save LogicBoxes restore costs with unknown timing.');
expect($catalogue['co.uk'] === ['currency' => 'CHF', 'prices' => ['price_renew' => 8.15]], 'Map grouped suffixes to the documented product key.');
expect($mockHttp->getRequestsCount() === 2, 'Fetch account currency and reseller costs.');

$connection = new class extends Connection {
    public array $registrar = ['registrar' => 'Netim', 'test_mode' => 1, 'config' => '{}'];
    public array $tld = ['id' => 7, 'tld' => '.co.uk', 'active' => 1, 'tld_registrar_id' => 2, 'price_registration' => '9.00'];
    public bool $scheduled = false;
    public array $metadata = [];

    public function __construct() {}

    public function transactional(Closure $func): mixed
    {
        return $func($this);
    }

    public function fetchAssociative(string $query, array $params = [], array $types = []): array|false
    {
        if ($this->scheduled && str_contains($query, 'FROM tld_registrar')) {
            return $params[0] === 2
                ? ['name' => 'LogicBoxes test', 'registrar' => 'Resellerclub', 'test_mode' => 1, 'config' => '{}']
                : ['name' => 'Netim live', 'registrar' => 'Netim', 'test_mode' => 0, 'config' => '{}'];
        }

        return str_contains($query, 'FROM tld_registrar') ? $this->registrar : $this->tld;
    }

    public function fetchAllAssociative(string $query, array $params = [], array $types = []): array
    {
        if (str_contains($query, 'FROM tld WHERE')) {
            return $params[0] === 2 ? [$this->tld] : [];
        }

        return [
            ['id' => 2, 'name' => 'LogicBoxes test', 'registrar' => 'Resellerclub', 'test_mode' => 1],
            ['id' => 3, 'name' => 'Netim live', 'registrar' => 'Netim', 'test_mode' => 0],
            ['id' => 4, 'name' => 'Unsupported', 'registrar' => 'Other', 'test_mode' => 0],
        ];
    }

    public function fetchOne(string $query, array $params = [], array $types = []): mixed
    {
        if (str_contains($query, 'FROM extension_meta')) {
            return $this->metadata[$params[3]]['meta_value'] ?? false;
        }

        return 1;
    }

    public function insert(string $table, array $data, array $types = []): int|string
    {
        $this->metadata[$data['meta_key']] = $data;

        return 1;
    }
};
$session = new class {
    public array $data = [];

    public function get(string $key): ?array
    {
        return $this->data[$key] ?? null;
    }

    public function delete(string $key): void
    {
        unset($this->data[$key]);
    }
};
$writer = new class {
    public array $changes = [];

    public function tldFindOneById(int $id): Tld
    {
        return new Tld();
    }

    public function tldUpdate(Tld $tld, array $changes): void
    {
        $this->changes[] = $changes;
    }

    public function normalizeTld(string $suffix): string
    {
        return '.' . strtolower(ltrim($suffix, '.'));
    }

    public function registrarGetRegistrarAdapter(TldRegistrar $account): object
    {
        if ($account->getRegistrar() === 'Other') {
            return new stdClass();
        }

        return new class {
            public function getTldPricing(array $tlds = []): array
            {
                throw new RuntimeException('Private registrar failure');
            }
        };
    }
};
$di = new Container();
$di['session'] = $session;
$di['dbal'] = $connection;
$currency = new class {
    public float $rate = 0.85;

    public function toBaseCurrency(string $code, float|int $amount): float
    {
        return $amount * $this->rate;
    }

    public function getCurrencyRepository(): self
    {
        return $this;
    }

    public function findDefault(): self
    {
        return $this;
    }

    public function getCode(): string
    {
        return 'GBP';
    }
};
$di['mod_service'] = $di->protect(static fn (string $module): object => $module === 'Servicedomain' ? $writer : $currency);
$service = new Service();
$service->setDi($di);
$session->data['domainpricing_adapter_preview'] = [
    'id' => 'test-preview',
    'expires' => time() + 60,
    'registrar_id' => 2,
    'registrar_version' => hash('sha256', serialize(['Netim', 1, '{}'])),
    'base' => 'GBP',
    'rates' => ['EUR' => 0.85],
    'rows' => [7 => [
        'tld' => '.co.uk',
        'changed' => true,
        'operations' => ['price_registration' => ['current' => '9.00', 'proposed' => 12.95]],
    ]],
];

$connection->tld['price_registration'] = '10.00';
try {
    $service->apply('test-preview', ['7']);
    throw new RuntimeException('A stale preview was accepted.');
} catch (InformationException) {
    expect($writer->changes === [], 'Reject a price changed since the preview.');
}
$preview = $service->getPreview();
$connection->tld['price_registration'] = '9.00';
$currency->rate = 0.90;
try {
    $service->apply('test-preview', ['7']);
    throw new RuntimeException('A preview using a stale exchange rate was accepted.');
} catch (InformationException $error) {
    expect(str_contains($error->getMessage(), 'EUR exchange rate changed') && $writer->changes === [], 'Reject stale exchange rates before writing any prices.');
}
$currency->rate = 0.85;
$service->apply('test-preview', ['7']);
expect($writer->changes === [['price_registration' => 12.95]], 'Write only the selected price through the domain service.');
expect($service->getPreview() === null, 'Consume the preview after apply.');

$preview['rows'][7]['changed'] = false;
$preview['rows'][7]['operations']['price_registration']['proposed'] = 9.0;
$session->data['domainpricing_adapter_preview'] = $preview;
$service->apply('test-preview', ['7']);
expect(count($writer->changes) === 1, 'Accept an unchanged selection without writing the price again.');

$savedUkTerms = $ukTerms + ['tld' => '.co.uk', 'sale_currency' => 'GBP', 'restore_price' => null];
$preview['test_mode'] = true;
$preview['rows'][7]['operations'] = [];
$preview['rows'][7]['redemption'] = $savedUkTerms;
$preview['rows'][7]['previous_redemption'] = null;
$session->data['domainpricing_adapter_preview'] = $preview;
$service->apply('test-preview', ['7']);
$stored = $connection->metadata['redemption_7'];
expect($stored['rel_id'] === '2' && $stored['rel_type'] === 'registrar_test', 'Scope terms to the registrar and environment.');
expect(json_decode($stored['meta_value'], true) === $savedUkTerms && count($writer->changes) === 1, 'Save redemption-only changes without editing sale prices.');

$extension = new class {
    public array $config = [];

    public function setConfig(array $config): void
    {
        $this->config = $config;
    }

    public function getConfig(string $extension): array
    {
        return $this->config;
    }
};
$scheduleDi = new Container();
$scheduleDi['dbal'] = $connection;
$scheduleDi['em'] = new class($connection) {
    private array $accounts = [];

    public function __construct(Connection $connection)
    {
        foreach ($connection->fetchAllAssociative('SELECT * FROM tld_registrar') as $row) {
            $account = new TldRegistrar();
            (new ReflectionProperty(TldRegistrar::class, 'id'))->setValue($account, $row['id']);
            $account->setName($row['name']);
            $account->setRegistrar($row['registrar']);
            $account->setTestMode((bool) $row['test_mode']);
            $this->accounts[$row['id']] = $account;
        }
    }

    public function getRepository(string $class): self
    {
        return $this;
    }

    public function findBy(array $criteria, array $order): array
    {
        return array_values($this->accounts);
    }

    public function find(string $class, int $id): ?TldRegistrar
    {
        return $this->accounts[$id] ?? null;
    }
};
$system = new class {
    private string $value = '{}';

    public function getParamValue(string $key, string $default): string
    {
        return $this->value;
    }

    public function setParamValue(string $key, string $value): void
    {
        $this->value = $value;
    }
};
$scheduleDi['logger'] = new \Psr\Log\NullLogger();
$scheduleDi['mod_service'] = $scheduleDi->protect(static fn (string $module): object => match ($module) {
    'Extension' => $extension,
    'System' => $system,
    default => $di['mod_service']($module),
});
$service->setDi($scheduleDi);
$schedule = new Schedule($scheduleDi, $service);
$schedule->save('04:00', ['2', '3'], 'margin', 15, '95');
$saved = $schedule->getConfig();
expect(array_keys($saved['registrars']) === [2, 3] && !isset($saved['tlds']), 'Schedule multiple accounts without fixed TLD selections.');
expect($saved['registrars'][2]['test_mode'] && !$saved['registrars'][3]['test_mode'], 'Retain each account environment.');
try {
    $schedule->save('04:00', ['4'], 'margin', 15, '95');
    throw new RuntimeException('An unsupported registrar was scheduled.');
} catch (InformationException) {
    expect($schedule->getConfig() === $saved, 'Preserve the existing schedule if a replacement is invalid.');
}

$connection->scheduled = true;
$schedule->save('00:00', ['2', '3'], 'margin', 15, '95');
$schedule->run();
$results = $schedule->getLastRun()['accounts'];
expect(count($results) === 2, 'Attempt the second registrar even if the first fails.');
expect(str_contains($results[0]['message'], 'Unable to retrieve TLD pricing'), 'Report the failed registrar with a safe error.');
expect($results[1]['message'] === 'Updated 0 TLD price sets.', 'Report the next registrar result independently.');

echo "Domain pricing tests passed.\n";
