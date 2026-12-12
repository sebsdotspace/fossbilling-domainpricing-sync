<?php

declare(strict_types=1);

namespace Box\Mod\Domainpricing\Api;

use Box\Mod\Domainpricing\Schedule;
use Box\Mod\Domainpricing\Compat\AbstractApi;
use Box\Mod\Domainpricing\Compat\InformationException;

require_once dirname(__DIR__) . '/CoreCompatibility.php';

final class Admin extends AbstractApi
{
    public function save_schedule(array $data): bool
    {
        $schedule = $this->getSchedule();
        $start = $data['start'] ?? null;
        $selected = $data['selected'] ?? null;
        $type = $data['type'] ?? null;
        $markup = filter_var($data['markup'] ?? null, FILTER_VALIDATE_FLOAT);
        $ending = $data['ending'] ?? null;
        if (!is_string($start) || !is_array($selected) || !is_string($type) || $markup === false || !is_string($ending)) {
            throw new InformationException('Select registrar accounts and enter a start time and pricing rule.');
        }

        $schedule->save($start, $selected, $type, $markup, $ending);

        return true;
    }

    public function disable_schedule(array $data): bool
    {
        $this->getSchedule()->disable();

        return true;
    }

    private function getSchedule(): Schedule
    {
        $this->checkPermissions('domainpricing', 'manage_settings');
        $this->checkPermissions('servicedomain', 'manage_tlds');
        $this->checkPermissions('servicedomain', 'manage_registrars');

        return new Schedule($this->getDi(), $this->getService());
    }

    public function preview(array $data): bool
    {
        $this->checkPermissions('servicedomain', 'manage_tlds');
        $this->checkPermissions('servicedomain', 'manage_registrars');

        $registrar = filter_var($data['registrar_id'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
        $markup = filter_var($data['markup'] ?? null, FILTER_VALIDATE_FLOAT);
        $type = $data['type'] ?? null;
        $ending = $data['ending'] ?? null;
        if ($registrar === false || $markup === false || !is_string($type) || !is_string($ending)) {
            throw new InformationException('Choose a registrar and enter valid pricing options.');
        }

        $this->getService()->preview($registrar, $type, $markup, $ending);

        return true;
    }

    public function apply(array $data): bool
    {
        $this->checkPermissions('servicedomain', 'manage_tlds');
        $this->checkPermissions('servicedomain', 'manage_registrars');

        $preview = $data['preview_id'] ?? null;
        $selected = $data['selected'] ?? null;
        if (!is_string($preview) || !is_array($selected)) {
            throw new InformationException('Select at least one TLD to update.');
        }

        $this->getService()->apply($preview, $selected);

        return true;
    }
}
