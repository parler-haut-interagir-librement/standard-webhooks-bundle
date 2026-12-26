<?php

declare(strict_types=1);

use ShipMonk\ComposerDependencyAnalyser\Config\Configuration;
use ShipMonk\ComposerDependencyAnalyser\Config\ErrorType;

/**
 * The bundle's declared dependencies, checked against the bundle installed on its own.
 *
 * - Symfony's HTTP client and its contracts, Doctrine DBAL and ORM, and Symfony Console are optional: their
 *   services are used only when the application has them; `NoPrivateNetworkHttpClient` guards the sender's client,
 *   which only `symfony/http-client` provides in a Symfony application.
 * - The Webhook component, and the RemoteEvent component its transport sends, are optional: the bundle signs the
 *   deliveries of `webhook.transport` only with `webhook_transport: true`, which needs `symfony/webhook`.
 * - Messenger is optional: the `Retry-After` of a receiver sets the delay of a retry only when the application sends
 *   its webhooks through it.
 * - The Scheduler is optional: the daily purge of the processed ids is scheduled only when it is installed.
 * - FrameworkBundle is optional: its vault gives the signing keys only with `signing_key_secret`, which needs
 *   `framework.secrets`.
 * - `phil/rate-limit-bundle` is optional: a refused delivery is reported to its channel of abuse only when the bundle
 *   defines the reporter.
 * - `phil/secrets-rotation-bundle` is optional: its key rings give the signing keys only with `signing_key_ring`.
 * - The `service()` function the test kernel wires with lives in the same file as `ContainerConfigurator`, from
 *   `symfony/dependency-injection`, which is required: it is loaded with the class, not by Composer's autoloader.
 */
return new Configuration()
    ->addPathToScan(__DIR__.'/src', isDev: false)
    ->addPathToScan(__DIR__.'/tests', isDev: true)
    ->ignoreErrorsOnPackages(['symfony/http-client', 'symfony/http-client-contracts', 'doctrine/dbal', 'doctrine/orm', 'symfony/console', 'symfony/messenger', 'symfony/remote-event', 'symfony/scheduler', 'symfony/webhook', 'symfony/framework-bundle', 'phil/rate-limit-bundle', 'phil/secrets-rotation-bundle'], [ErrorType::DEV_DEPENDENCY_IN_PROD])
    ->ignoreUnknownFunctions(['Symfony\Component\DependencyInjection\Loader\Configurator\service']);
