<?php

declare(strict_types=1);

namespace Box\Mod\Domainpricing;

use Box\Mod\Domainpricing\Compat\InformationException;
use Box\Mod\Servicedomain\Entity\TldRegistrar;
use Box\Mod\Servicedomain\TldFieldDefinitions;
use Pimple\Container;

final class RegistrarPricing
{
    public function __construct(private readonly Container $di)
    {
    }

    public function accounts(): array
    {
        $accounts = [];
        $repository = $this->di['em']->getRepository(TldRegistrar::class);
        foreach ($repository->findBy([], ['name' => 'ASC', 'id' => 'ASC']) as $account) {
            if ($this->adapter($account) === null) {
                continue;
            }
            $accounts[] = [
                'id' => $account->getId(),
                'name' => $account->getName(),
                'registrar' => $account->getRegistrar(),
                'test_mode' => (bool) $account->isTestMode(),
            ];
        }

        return $accounts;
    }

    private function adapter(TldRegistrar $account): ?object
    {
        try {
            $adapter = $this->di['mod_service']('Servicedomain')->registrarGetRegistrarAdapter($account);
            if (!method_exists($adapter, 'getTldPricing') || !is_callable([$adapter, 'getTldPricing'])) {
                return null;
            }
            $method = new \ReflectionMethod($adapter, 'getTldPricing');
            if (!$method->isPublic() || $method->getNumberOfRequiredParameters() > 0 || $method->getNumberOfParameters() < 1) {
                return null;
            }

            $parameter = $method->getParameters()[0];
            $type = $parameter->getType();
            if ($parameter->isPassedByReference() || ($type !== null
                && (!$type instanceof \ReflectionNamedType || !in_array($type->getName(), ['array', 'iterable', 'mixed'], true)))) {
                return null;
            }

            return $adapter;
        } catch (\Throwable) {
            $this->di['logger']->warning('Could not load registrar account {id} for pricing.', ['id' => $account->getId()]);

            return null;
        }
    }

    public function quotes(int $id, array $tlds, ?bool $expectedTestMode = null): array
    {
        $account = $this->di['em']->find(TldRegistrar::class, $id);
        if (!$account instanceof TldRegistrar || ($adapter = $this->adapter($account)) === null) {
            throw new InformationException('The registrar account is unavailable or its adapter does not support TLD pricing.');
        }
        if ($expectedTestMode !== null && (bool) $account->isTestMode() !== $expectedTestMode) {
            throw new InformationException('The registrar environment changed. Review the account settings.');
        }

        $requested = [];
        foreach ($tlds as $suffix) {
            if (!is_string($suffix)) {
                throw new InformationException('Invalid requested TLD.');
            }
            $requested[$this->normalize($suffix)] = true;
        }
        try {
            $catalogue = $adapter->getTldPricing(array_keys($requested));
        } catch (\Throwable) {
            throw new InformationException('Unable to retrieve TLD pricing. Check the registrar account and API availability.');
        }
        if (!is_array($catalogue)) {
            throw new InformationException('The registrar returned an invalid price list.');
        }

        $quotes = [];
        foreach ($catalogue as $suffix => $quote) {
            if (!is_string($suffix) || !is_array($quote)) {
                throw new InformationException('Invalid registrar quote.');
            }
            $key = $this->normalize($suffix);
            if ($requested && !isset($requested[$key])) {
                continue;
            }
            if (isset($quotes[$key])) {
                throw new InformationException('Duplicate TLD in registrar catalogue.');
            }
            $quotes[$key] = self::quote($quote);
        }

        return $quotes;
    }

    public function normalize(string $suffix): string
    {
        return $this->di['mod_service']('Servicedomain')->normalizeTld($suffix);
    }

    private static function currency(mixed $code): string
    {
        if (!is_string($code) || !preg_match('/^[A-Z]{3}$/D', $code)) {
            throw new InformationException('Invalid registrar currency.');
        }

        return $code;
    }

    private static function cost(mixed $cost): ?float
    {
        if ($cost === null) {
            return null;
        }
        if ((!is_int($cost) && !is_float($cost)) || !is_finite($cost) || $cost < 0) {
            throw new InformationException('Invalid registrar cost.');
        }

        return (float) $cost;
    }

    private static function quote(array $quote): array
    {
        $years = $quote['price_years'] ?? null;
        if (!is_int($years) || $years < 1 || !is_array($quote['prices'] ?? null)) {
            throw new InformationException('Invalid pricing period or missing registrar prices.');
        }
        $result = ['currency' => self::currency($quote['currency'] ?? null), 'price_years' => $years, 'prices' => []];
        foreach (Pricing::FIELDS as $field) {
            $result['prices'][$field] = self::cost($quote['prices'][$field] ?? null);
        }
        if (isset($quote['redemption'])) {
            $terms = $quote['redemption'];
            if (!is_array($terms)) {
                throw new InformationException('Invalid redemption terms.');
            }
            $result['redemption'] = ['currency' => self::currency($terms['currency'] ?? null)];
            foreach (['renewal_grace_days', 'redemption_days'] as $field) {
                $days = $terms[$field] ?? null;
                if ($days !== null && (!is_int($days) || $days < 0)) {
                    throw new InformationException('Invalid registrar grace or redemption period.');
                }
                $result['redemption'][$field] = $days;
            }
            $result['redemption']['grace_cost'] = self::cost($terms['grace_cost'] ?? null);
            $result['redemption']['restore_cost'] = $result['redemption']['redemption_days'] === 0
                ? null : self::cost($terms['restore_cost'] ?? null);
        }
        if (isset($quote['registration'])) {
            $result['registration'] = self::registration($quote['registration']);
        }

        return $result;
    }

    private static function registration(mixed $settings): array
    {
        if (!is_array($settings)) {
            throw new InformationException('Invalid registrar registration terms.');
        }
        $flag = $settings['require_transfer_code'] ?? false;
        if (!is_bool($flag)) {
            throw new InformationException('Invalid transfer code requirement.');
        }
        $result = ['require_transfer_code' => $flag];
        if (isset($settings['years'])) {
            $years = $settings['years'];
            if (!is_array($years) || !$years || !array_is_list($years)) {
                throw new InformationException('Invalid registration periods.');
            }
            foreach ($years as $year) {
                if (!is_int($year) || $year < 1 || $year > 32767) {
                    throw new InformationException('Invalid registration period.');
                }
            }
            $years = array_unique($years);
            sort($years, SORT_NUMERIC);
            if (strlen(implode(',', $years)) > 255) {
                throw new InformationException('Registration period list is too long.');
            }
            $result['years'] = $years;
        }
        if (isset($settings['additional_fields'])) {
            $result['additional_fields'] = TldFieldDefinitions::normalize($settings['additional_fields']);
        }

        return $result;
    }
}
