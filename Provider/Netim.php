<?php

declare(strict_types=1);

namespace Box\Mod\Domainpricing\Provider;

use Box\Mod\Domainpricing\Compat\InformationException;

require_once dirname(__DIR__) . '/CoreCompatibility.php';

final class Netim implements PriceProvider
{
    public function getPrices(#[\SensitiveParameter] array $configuration, bool $testMode, array $tlds = []): array
    {
        $username = trim((string) ($configuration['Username'] ?? ''));
        $password = (string) ($configuration['Password'] ?? '');
        if ($username === '' || trim($password) === '') {
            throw new InformationException('Set the reseller username and password in the Netim registrar configuration.');
        }
        if (!class_exists(\SoapClient::class)) {
            throw new InformationException('The Netim price provider requires PHP SOAP.');
        }

        $host = $testMode ? 'oteapi.netim.com' : 'api.netim.com';
        try {
            $soap = new \SoapClient("https://$host/2.0/api-secured.wsdl", [
                'connection_timeout' => 10,
                'stream_context' => stream_context_create(['http' => ['timeout' => 20, 'follow_location' => 0]]),
                'trace' => false,
            ]);
        } catch (\SoapFault) {
            $environment = $testMode ? 'OT&E' : 'live';
            throw new InformationException('Could not load the Netim :environment SOAP endpoint. Try again when the endpoint is reachable.', [':environment' => $environment]);
        }

        try {
            $session = $soap->sessionOpen(strtoupper($username), $password, 'EN');
            try {
                $rows = $soap->domainPriceList($session);
                if (!is_array($rows) || $rows === []) {
                    throw new InformationException('Netim returned an empty or invalid price list.');
                }
                $catalogue = self::normalise($rows);
                foreach ($tlds as $tld) {
                    if (isset($catalogue[$tld])) {
                        $details = $soap->domainTldInfo($session, strtoupper($tld));
                        $catalogue[$tld] += self::tldTerms($details);
                    }
                }
            } finally {
                $soap->sessionClose($session);
            }
        } catch (\SoapFault) {
            throw new InformationException('Netim could not return pricing. Check the registrar credentials, environment and API access.');
        }

        return $catalogue;
    }

    public static function tldTerms(object $details): array
    {
        $epp = $details->HasEppCode ?? null;
        $period = $details->PeriodCreate ?? null;

        return [
            'redemption' => self::redemptionTerms($details),
            'registration' => [
                'has_epp_code' => in_array($epp, [0, 1, '0', '1', false, true], true) ? (bool) $epp : null,
                'period_create' => is_string($period) ? $period : null,
            ],
        ];
    }

    public static function redemptionTerms(object $details): array
    {
        $currency = $details->FeeCurrency ?? null;
        if (!is_string($currency) || !preg_match('/^[A-Z]{3}$/D', strtoupper(trim($currency)))) {
            throw new InformationException('Netim did not return a currency for the TLD restoration terms.');
        }
        $grace = filter_var($details->DelaiRenewAfterExpiration ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 0]]);
        $days = filter_var($details->DelaiRestoreAfterDelete ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 0]]);
        $fee = $details->Fee4Restore ?? null;

        return [
            'currency' => strtoupper(trim($currency)),
            'restore_cost' => $days !== 0 && is_numeric($fee) && is_finite((float) $fee)
                && ((float) $fee > 0 || ($days !== false && (float) $fee === 0.0)) ? (float) $fee : null,
            'renewal_grace_days' => $grace === false ? null : $grace,
            'redemption_days' => $days === false ? null : $days,
        ];
    }

    public static function normalise(array $rows): array
    {
        $catalogue = [];
        foreach ($rows as $row) {
            if (!is_object($row) || !is_string($row->tld ?? null)) {
                throw new InformationException('Netim returned an invalid TLD price.');
            }
            $tld = strtolower(ltrim(trim($row->tld), '.'));
            if ($tld === '' || isset($catalogue[$tld])) {
                throw new InformationException('Netim returned an empty or duplicate TLD.');
            }
            $prices = [];
            foreach (['Registration' => 'price_registration', 'Renewal' => 'price_renew', 'Transfer' => 'price_transfer'] as $operation => $field) {
                // Use standard costs so temporary discounts do not lower future selling prices.
                $standard = $row->{'StandardFee4' . $operation} ?? null;
                $current = $row->{'Fee4' . $operation} ?? null;
                $cost = is_numeric($standard) && (float) $standard > 0 ? $standard : $current;
                if (is_numeric($cost) && is_finite((float) $cost)
                    && ((float) $cost > 0 || ($field === 'price_transfer' && (float) $cost === 0.0))) {
                    $prices[$field] = (float) $cost;
                }
            }
            $catalogue[$tld] = ['currency' => 'EUR', 'prices' => $prices];
        }

        return $catalogue;
    }
}
