<?php

declare(strict_types=1);

namespace Box\Mod\Domainpricing\Controller;

use Box\Mod\Domainpricing\Compat\App;
use Box\Mod\Domainpricing\Compat\InjectionAwareInterface;
use Box\Mod\Domainpricing\Schedule;
use Pimple\Container;

require_once dirname(__DIR__) . '/CoreCompatibility.php';

final class Admin implements InjectionAwareInterface
{
    private Container $di;

    public function setDi(Container $di): void
    {
        $this->di = $di;
    }

    public function getDi(): Container
    {
        return $this->di;
    }

    public function fetchNavigation(): array
    {
        return [
            'subpages' => [[
                'location' => 'extensions',
                'label' => 'Domain Pricing Sync',
                'index' => 2010,
                'uri' => $this->di['url']->adminLink('domainpricing'),
                'class' => '',
            ]],
        ];
    }

    public function register(App &$app): void
    {
        $app->get('/domainpricing', 'get_index', [], static::class);
        $app->get('/domainpricing/schedule', 'get_schedule', [], static::class);
        $app->get('/domainpricing/redemption', 'get_redemption', [], static::class);
    }

    public function get_index(App $app): string
    {
        $this->checkAccess();
        $service = $this->di['mod_service']('Domainpricing');

        return $app->render('mod_domainpricing_index', [
            'registrars' => $service->getRegistrars(),
            'preview' => $service->getPreview(),
            'can_schedule' => $this->di['mod_service']('Staff')->hasPermission(null, 'domainpricing', 'manage_settings'),
        ]);
    }

    public function get_schedule(App $app): string
    {
        $this->checkAccess();
        $this->di['mod_service']('Staff')->checkPermissionsAndThrowException('domainpricing', 'manage_settings');
        $service = $this->di['mod_service']('Domainpricing');
        $schedule = new Schedule($this->di, $service);

        return $app->render('mod_domainpricing_schedule', [
            'registrars' => $service->getRegistrars(),
            'schedule' => $schedule->getConfig(),
            'last_run' => $schedule->getLastRun(),
            'timezone' => date_default_timezone_get(),
        ]);
    }

    public function get_redemption(App $app): string
    {
        $this->checkAccess();

        return $app->render('mod_domainpricing_redemption', [
            'rows' => $this->di['mod_service']('Domainpricing')->getSavedRedemptionTerms(),
        ]);
    }

    private function checkAccess(): void
    {
        $this->di['is_admin_logged'];
        $staff = $this->di['mod_service']('Staff');
        $staff->checkPermissionsAndThrowException('servicedomain', 'manage_tlds');
        $staff->checkPermissionsAndThrowException('servicedomain', 'manage_registrars');
    }
}
