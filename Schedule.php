<?php

declare(strict_types=1);

namespace Box\Mod\Domainpricing;

use DateTimeImmutable;
use Box\Mod\Domainpricing\Compat\InformationException;
use Pimple\Container;

require_once __DIR__ . '/CoreCompatibility.php';

final class Schedule
{
    private const EXTENSION = 'mod_domainpricing';
    private const LAST_RUN = 'domainpricing_last_scheduled_run';
    private const LOCK_SQL = "CONCAT('domainpricing:', SHA1(DATABASE()))";

    public function __construct(private readonly Container $di, private readonly Service $service)
    {
    }

    public function getConfig(): array
    {
        return $this->di['mod_service']('Extension')->getConfig(self::EXTENSION)['schedule'] ?? [];
    }

    public function getLastRun(): array
    {
        $value = $this->di['mod_service']('System')->getParamValue(self::LAST_RUN, '{}');

        return json_decode($value, true) ?: [];
    }

    public function save(string $start, array $selected, string $type, float $markup, string $ending): void
    {
        if (!preg_match('/^(?:[01][0-9]|2[0-3]):[0-5][0-9]$/D', $start)) {
            throw new InformationException('Enter a daily start time.');
        }
        Pricing::validateRule($type, $markup, $ending);

        $available = array_column($this->service->getRegistrars(), null, 'id');
        $registrars = [];
        foreach ($selected as $id) {
            if ((!is_int($id) && !is_string($id)) || !ctype_digit((string) $id) || !isset($available[$id])) {
                throw new InformationException('Select configured registrar accounts with pricing support.');
            }
            $registrars[$id] = [
                'registrar_id' => (int) $id,
                'registrar_name' => $available[$id]['name'],
                'test_mode' => (bool) $available[$id]['test_mode'],
            ];
        }
        if (!$registrars) {
            throw new InformationException('Select at least one registrar account for the schedule.');
        }
        $this->store(compact('start', 'registrars', 'type', 'markup', 'ending'));
    }

    public function disable(): void
    {
        $this->store([]);
    }

    private function store(array $schedule): void
    {
        if (!$this->lock()) {
            throw new InformationException('The automated sync is running. Try saving again after it finishes.');
        }

        try {
            $this->di['mod_service']('Extension')->setConfig(['ext' => self::EXTENSION, 'schedule' => $schedule]);
        } finally {
            $this->unlock();
        }
    }

    public static function isDue(DateTimeImmutable $localTime, string $start, ?string $lastDate): bool
    {
        $clock = $localTime->format('H:i');

        return $clock >= $start && $localTime->format('Y-m-d') !== $lastDate;
    }

    public function run(): void
    {
        if (!$this->getConfig() || !$this->lock()) {
            return;
        }

        try {
            $schedule = $this->getConfig();
            $registrars = $schedule['registrars'] ?? (!empty($schedule['tlds']) ? [$schedule] : []);
            if (!$registrars) {
                return;
            }

            $now = new DateTimeImmutable();
            $last = $this->getLastRun();
            if (!self::isDue($now, $schedule['start'], $last['date'] ?? null)) {
                return;
            }

            $system = $this->di['mod_service']('System');
            $result = [
                'date' => $now->format('Y-m-d'),
                'time' => $now->format('H:i T'),
                'accounts' => [],
            ];
            $system->setParamValue(self::LAST_RUN, json_encode($result, JSON_THROW_ON_ERROR));
            foreach ($registrars as $registrar) {
                $result['accounts'][] = $this->syncAccount($registrar + $schedule);
                $system->setParamValue(self::LAST_RUN, json_encode($result, JSON_THROW_ON_ERROR));
            }
        } finally {
            $this->unlock();
        }
    }

    private function syncAccount(array $account): array
    {
        $name = $account['registrar_name'];
        try {
            $count = $this->service->runScheduledSync($account);
            $message = "Updated $count TLD price sets.";
            $this->di['logger']->info('Automated domain pricing sync for {registrar} updated {count} TLD price sets.', ['registrar' => $name, 'count' => $count]);
        } catch (\Throwable $error) {
            $message = $error instanceof InformationException ? $error->getMessage() : 'Price sync failed. Check the FOSSBilling cron log.';
            $this->di['logger']->error('Automated domain pricing sync failed for {registrar} ({type}): {reason}', [
                'registrar' => $name,
                'type' => $error::class,
                'reason' => $error instanceof InformationException ? $message : 'Unexpected error',
            ]);
        }

        return ['registrar' => $name, 'message' => $message];
    }

    private function lock(): bool
    {
        return (int) $this->connection()->fetchOne('SELECT GET_LOCK(' . self::LOCK_SQL . ', 0)') === 1;
    }

    private function unlock(): void
    {
        $this->connection()->fetchOne('SELECT RELEASE_LOCK(' . self::LOCK_SQL . ')');
    }

    private function connection(): \Doctrine\DBAL\Connection
    {
        return $this->di['dbal'] ?? $this->di['em']->getConnection();
    }
}
