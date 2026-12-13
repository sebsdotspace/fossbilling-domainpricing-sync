<?php

declare(strict_types=1);

use Box\Mod\Domainpricing\RegistrarPricing;
use Box\Mod\Domainpricing\Service;
use Box\Mod\Servicedomain\Entity\TldRegistrar;
use Doctrine\DBAL\Connection;
use FOSSBilling\Core\Exception\InformationException;
use Pimple\Container;
use Psr\Log\NullLogger;

use function Tests\Helpers\setEntityId;

require_once dirname(__DIR__, 2) . '/Pricing.php';
require_once dirname(__DIR__, 2) . '/RegistrarPricing.php';
require_once dirname(__DIR__, 2) . '/Redemption.php';
require_once dirname(__DIR__, 2) . '/Service.php';

final class ExamplePricingAdapter
{
    public array $requests = [];
    public array $fieldRequests = [];
    public array $quotes = [
        '.co.uk' => [
            'currency' => 'EUR',
            'price_years' => 1,
            'prices' => ['price_registration' => 10, 'price_renew' => null, 'price_transfer' => 0],
            'registration' => ['years' => [3, 1, 3], 'require_transfer_code' => null],
            'redemption' => ['currency' => 'EUR', 'redemption_days' => 30, 'restore_cost' => 20],
        ],
    ];

    public function getTldPricing(array $tlds = [], bool $includeFields = false): array
    {
        $this->requests[] = $tlds;
        $this->fieldRequests[] = $includeFields;

        return $this->quotes;
    }
}

function pricingFixture(array $adapters): Container
{
    $accounts = [];
    foreach ($adapters as $id => $adapter) {
        $account = new TldRegistrar();
        setEntityId($account, $id);
        $account->setRegistrar('Example');
        $account->setName('Account ' . $id);
        $account->setTestMode(true);
        $accounts[$id] = $account;
    }
    $repository = Mockery::mock();
    $repository->shouldReceive('findBy')->andReturn(array_values($accounts));
    $em = Mockery::mock();
    $em->shouldReceive('getRepository')->with(TldRegistrar::class)->andReturn($repository);
    $em->shouldReceive('find')->andReturnUsing(static fn ($class, $id) => $accounts[$id] ?? null);
    $domain = Mockery::mock(Box\Mod\Servicedomain\Service::class)->makePartial();
    $domain->shouldReceive('registrarGetRegistrarAdapter')->andReturnUsing(static function ($account) use ($adapters) {
        return $adapters[$account->getId()] ?? throw new RuntimeException('Private registrar error');
    });
    $staff = Mockery::mock();
    $staff->shouldReceive('checkPermissionsAndThrowException')->with('servicedomain', 'manage_tlds');
    $staff->shouldReceive('checkPermissionsAndThrowException')->with('servicedomain', 'manage_registrars');
    $currency = Mockery::mock();
    $currency->shouldReceive('getCurrencyRepository->findDefault->getCode')->andReturn('GBP');
    $currency->shouldReceive('toBaseCurrency')->with('EUR', 1)->andReturn(0.8);
    $di = new Container();
    $di['em'] = $em;
    $di['logger'] = new NullLogger();
    $di['mod_service'] = $di->protect(static fn ($name) => match ($name) {
        'Servicedomain' => $domain,
        'Currency' => $currency,
        'Staff' => $staff,
    });

    return $di;
}

test('account discovery isolates broken and unsupported adapters and never requests prices', function (): void {
    $adapter = new ExamplePricingAdapter();
    $di = pricingFixture([
        1 => null,
        2 => new stdClass(),
        3 => $adapter,
        4 => new class {
            public function __call(string $name, array $args): array
            {
                return [];
            }
        },
        5 => new class {
            public function getTldPricing(string $suffix = ''): array
            {
                return [];
            }
        },
    ]);
    $service = new Service();
    $service->setDi($di);
    expect($service->getRegistrars())->toBe([['id' => 3, 'name' => 'Account 3', 'registrar' => 'Example', 'test_mode' => true]])
        ->and($adapter->requests)->toBe([])
        ->and(fn () => $service->getTldPricing(2))->toThrow(InformationException::class);
});

test('pricing-only accounts accept one argument and are excluded from imports', function (): void {
    $adapter = new class {
        public array $requests = [];

        public function getTldPricing(array $tlds = []): array
        {
            $this->requests[] = func_get_args();

            return ['.com' => ['currency' => 'EUR', 'price_years' => 1, 'prices' => ['price_registration' => 10]]];
        }
    };
    $service = new Service();
    $service->setDi(pricingFixture([1 => $adapter, 2 => new ExamplePricingAdapter()]));
    expect(array_column($service->getRegistrars(), 'id'))->toBe([1, 2])
        ->and(array_column($service->getRegistrars(true), 'id'))->toBe([2])
        ->and($service->getTldPricing(1, ['.com'])['.com']['prices']['price_registration'])->toBe(10.0)
        ->and(fn () => $service->getTldPricing(1, [], true))->toThrow(InformationException::class, 'does not support TLD import')
        ->and($adapter->requests)->toBe([[['.com']]]);
});

test('full and targeted requests default unset transfer codes to false and preserve free transfers', function (): void {
    $adapter = new ExamplePricingAdapter();
    $service = new Service();
    $service->setDi(pricingFixture([5 => $adapter]));
    $catalogue = $service->getTldPricing(5);
    expect($catalogue['.co.uk']['registration'])->toBe(['require_transfer_code' => false, 'years' => [1, 3]])
        ->and($catalogue['.co.uk']['prices']['price_transfer'])->toBe(0.0)
        ->and($service->getTldPricing(5, ['CO.UK', '.co.uk']))->toBe($catalogue)
        ->and($service->getTldPricing(5, ['.other']))->toBe([])
        ->and($adapter->requests)->toBe([[], ['.co.uk'], ['.other']]);
});

test('only imports request and validate field metadata', function (): void {
    $adapter = new ExamplePricingAdapter();
    $service = new Service();
    $service->setDi(pricingFixture([5 => $adapter]));
    $settings = &$adapter->quotes['.co.uk']['registration'];
    $settings['additional_fields'] = [['key' => 'company', 'type' => 'text', 'label' => 'Company']];
    $settings['missing_translations'] = ['company'];
    $import = $service->getTldPricing(5, [], true);
    expect($import['.co.uk']['registration']['additional_fields'][0]['key'])->toBe('company')
        ->and($import['.co.uk']['registration']['missing_translations'])->toBe(['company']);

    $settings['additional_fields'] = 'invalid';
    $settings['additional_fields_blocked'] = true;
    expect($service->getTldPricing(5)['.co.uk']['registration'])->toBe(['require_transfer_code' => false, 'years' => [1, 3]])
        ->and(fn () => $service->getTldPricing(5, [], true))->toThrow(InformationException::class);
    expect($adapter->fieldRequests)->toBe([true, false, true]);
});

test('invalid or ambiguous costs cannot become selling prices', function (): void {
    $adapter = new ExamplePricingAdapter();
    $pricing = new RegistrarPricing(pricingFixture([1 => $adapter]));
    foreach ([-1, INF, '0', true] as $invalid) {
        $adapter->quotes['.co.uk']['prices']['price_transfer'] = $invalid;
        expect(fn () => $pricing->quotes(1, []))->toThrow(InformationException::class);
    }
    $adapter->quotes['.co.uk']['prices']['price_transfer'] = 0;
    $adapter->quotes['CO.UK'] = $adapter->quotes['.co.uk'];
    expect(fn () => $pricing->quotes(1, []))->toThrow(InformationException::class);
});

test('adapter failures are sanitised and environment changes stop scheduled requests', function (): void {
    $adapter = new class {
        public function getTldPricing(array $tlds = [], bool $includeFields = false): array
        {
            throw new RuntimeException('Private registrar error');
        }
    };
    $pricing = new RegistrarPricing(pricingFixture([1 => $adapter]));
    expect(fn () => $pricing->quotes(1, ['.co.uk'], false))->toThrow(InformationException::class, 'The registrar environment changed')
        ->and(fn () => $pricing->quotes(1, []))->toThrow(InformationException::class, 'Unable to retrieve TLD pricing.');
});

test('manual previews and scheduled pricing use assigned TLDs without a catalogue fallback', function (): void {
    $adapter = new ExamplePricingAdapter();
    $adapter->quotes['.multi'] = array_replace($adapter->quotes['.co.uk'], ['price_years' => 2]);
    $di = pricingFixture([5 => $adapter]);
    $db = Mockery::mock(Connection::class);
    $db->shouldReceive('fetchAssociative')->andReturn(['registrar' => 'Example', 'name' => 'Account 5', 'config' => '{}', 'test_mode' => true]);
    $db->shouldReceive('fetchAllAssociative')->with(Mockery::on(static fn ($sql) => str_contains($sql, 'tld_registrar_id = ? AND active = 1')), [5])->andReturn([
        ['id' => 1, 'tld' => '.co.uk', 'price_registration' => '6.00', 'price_transfer' => '2.00'],
        ['id' => 2, 'tld' => '.multi'],
        ['id' => 3, 'tld' => '.missing'],
    ]);
    $db->shouldReceive('fetchAllKeyValue')->andReturn([]);
    $di['dbal'] = $db;
    $session = Mockery::mock();
    $session->shouldReceive('delete')->once();
    $session->shouldReceive('set')->once()->andReturnUsing(function ($key, $plan): void {
        expect(array_keys($plan['rows']))->toBe([1])
            ->and($plan['rows'][1]['operations']['price_registration']['proposed'])->toBe(10.0)
            ->and($plan['rows'][1]['operations']['price_transfer']['proposed'])->toBe(0.0)
            ->and($plan['rows'][1]['redemption']['restore_price'])->toBe(20.0)
            ->and($plan['skipped'])->toBe(['.multi' => 'Multi-year price', '.missing' => 'No quote']);
    });
    $di['session'] = $session;
    $service = new Service();
    $service->setDi($di);
    $service->preview(5, 'margin', 20, 'cent');
    $schedule = ['registrar_id' => 5, 'test_mode' => true, 'type' => 'margin', 'markup' => 20, 'ending' => 'cent'];
    expect($service->runScheduledSync($schedule + ['tlds' => []]))->toBe(0)
        ->and($service->runScheduledSync($schedule + ['tlds' => [2 => '.multi']]))->toBe(0)
        ->and($adapter->fieldRequests)->toBe([false, false])
        ->and($adapter->requests)->toBe([['.co.uk', '.multi', '.missing'], ['.multi']]);
});
