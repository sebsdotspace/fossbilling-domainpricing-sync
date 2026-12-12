<?php

declare(strict_types=1);

namespace Box\Mod\Domainpricing\Provider;

use Box\Mod\Domainpricing\Compat\InformationException;
use Symfony\Component\HttpClient\HttpClient;
use Symfony\Contracts\HttpClient\Exception\ExceptionInterface;
use Symfony\Contracts\HttpClient\HttpClientInterface;

require_once dirname(__DIR__) . '/CoreCompatibility.php';

final class LogicBoxes implements PriceProvider
{
    // https://manage.resellerclub.com/kb/node/1918
    private const PRODUCT_KEYS = [
        'domcno' => 'com',
        'dotnet' => 'net',
        'domorg' => 'org',
        'dombiz' => 'biz',
        'dominfo' => 'info',
        'domus' => 'us',
        'dotasia' => 'asia',
        'dotca' => 'ca',
        'dotcc' => 'cc',
        'dotclub' => 'club',
        'dotcn' => 'cn',
        'dotco' => 'co',
        'dotde' => 'de',
        'dotes' => 'es',
        'doteu' => 'eu',
        'dotin' => 'in',
        'dotme' => 'me',
        'dotmobi' => 'mobi',
        'dotname' => 'name',
        'dotnl' => 'nl',
        'dotpro' => 'pro',
        'dotru' => 'ru',
        'dottel' => 'tel',
        'dottv' => 'tv',
        'dotuk' => 'uk',
        'dotws' => 'ws',
        'dotxxx' => 'xxx',
        'thirdleveldotau' => 'com.au net.au',
        'thirdleveldotcn' => 'com.cn net.cn org.cn',
        'thirdleveldotco' => 'com.co net.co nom.co',
        'thirdleveldotin' => 'co.in net.in org.in gen.in firm.in ind.in',
        'thirdleveldotnz' => 'co.nz net.nz org.nz',
        'thirdleveldotuk' => 'co.uk me.uk org.uk',
        'centralniccocom' => 'co.com',
        'centralnicukcom' => 'uk.com',
        'centralnicuscom' => 'us.com',
    ];

    public function __construct(private readonly ?HttpClientInterface $httpClient = null)
    {
    }

    public function getPrices(#[\SensitiveParameter] array $configuration, bool $testMode, array $tlds = []): array
    {
        $userId = $configuration['userid'] ?? null;
        $apiKey = $configuration['api-key'] ?? null;
        if ((!is_string($userId) && !is_int($userId)) || !ctype_digit((string) $userId) || !is_string($apiKey) || trim($apiKey) === '') {
            throw new InformationException('Set the LogicBoxes reseller ID and API key in the registrar configuration.');
        }

        $client = $this->httpClient ?? HttpClient::create();
        $host = $testMode ? 'test.httpapi.com' : 'httpapi.com';
        $auth = ['auth-userid' => $userId, 'api-key' => $apiKey];

        $details = $this->fetch($client, $host, 'resellers/details', $auth);
        // Reseller costs are charged in the parent reseller's selling currency.
        $currency = $details['parentsellingcurrencysymbol'] ?? null;
        if (!is_string($currency) || !preg_match('/^[A-Z]{3}$/D', strtoupper(trim($currency)))) {
            throw new InformationException('LogicBoxes did not return the cost currency for this account.');
        }

        $costs = $this->fetch($client, $host, 'products/reseller-cost-price', $auth);
        $catalogue = self::normalise($costs, strtoupper(trim($currency)));
        if (!$catalogue) {
            throw new InformationException('LogicBoxes returned no usable one-year costs for the supported TLDs.');
        }

        return $catalogue;
    }

    private function fetch(HttpClientInterface $client, string $host, string $resource, #[\SensitiveParameter] array $auth): array
    {
        try {
            $response = $client->request('GET', "https://$host/api/$resource.json", [
                'query' => $auth,
                'max_redirects' => 0,
                'timeout' => 10,
                'max_duration' => 12,
            ])->toArray();
        } catch (ExceptionInterface) {
            // The HTTP client's exception can contain the authenticated URL.
            throw new InformationException('LogicBoxes did not return a valid response. Check the account credentials, environment and API access.');
        }

        $status = $response['status'] ?? null;
        if (is_string($status) && in_array(strtolower($status), ['error', 'failed', 'failure'], true)) {
            throw new InformationException('LogicBoxes rejected the request. Check the account credentials, environment and allowed API IP addresses.');
        }

        return $response;
    }

    public static function normalise(array $costs, string $currency): array
    {
        $catalogue = [];
        foreach (self::PRODUCT_KEYS as $productKey => $suffixes) {
            $product = $costs[$productKey] ?? null;
            if (!is_array($product)) {
                continue;
            }
            $prices = [];
            foreach (['addnewdomain' => 'price_registration', 'renewdomain' => 'price_renew', 'addtransferdomain' => 'price_transfer'] as $operation => $field) {
                $terms = $product[$operation] ?? null;
                $cost = is_array($terms) ? ($terms[1] ?? null) : null;
                if (is_numeric($cost) && is_finite((float) $cost) && (float) $cost > 0) {
                    $prices[$field] = (float) $cost;
                }
            }
            $restore = $product['restoredomain'] ?? null;
            $restore = is_array($restore) ? ($restore[1] ?? null) : null;
            if ($prices || (is_numeric($restore) && is_finite((float) $restore) && (float) $restore > 0)) {
                foreach (explode(' ', $suffixes) as $tld) {
                    $catalogue[$tld] = ['currency' => $currency, 'prices' => $prices];
                    if (is_numeric($restore) && is_finite((float) $restore) && (float) $restore > 0) {
                        $catalogue[$tld]['redemption'] = [
                            'currency' => $currency,
                            'restore_cost' => (float) $restore,
                            'renewal_grace_days' => null,
                            'redemption_days' => null,
                        ];
                    }
                }
            }
        }

        return $catalogue;
    }
}
