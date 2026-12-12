<?php

declare(strict_types=1);

namespace Box\Mod\Domainpricing\Compat;

foreach ([
    AbstractApi::class => [\FOSSBilling\Core\Api\AbstractApi::class, \FOSSBilling\Api\AbstractApi::class],
    App::class => [\FOSSBilling\Core\Http\App::class, \Box_App::class],
    InformationException::class => [\FOSSBilling\Core\Exception\InformationException::class, \FOSSBilling\InformationException::class],
    InjectionAwareInterface::class => [\FOSSBilling\Core\Container\InjectionAwareInterface::class, \FOSSBilling\InjectionAwareInterface::class],
    BaseException::class => [\FOSSBilling\Core\Exception\BaseException::class, \FOSSBilling\Exception::class],
] as $alias => [$current, $legacy]) {
    if (class_exists($current) || interface_exists($current)) {
        class_alias($current, $alias);
    } elseif (class_exists($legacy) || interface_exists($legacy)) {
        class_alias($legacy, $alias);
    }
}
