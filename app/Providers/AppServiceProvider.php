<?php

namespace App\Providers;

use App\Models\User;
use App\Workflows\ConveyorDeliveries;
use App\Workflows\DeploymentSupervisor;
use App\Workflows\McpWorkflows;
use App\Workflows\Monitoring;
use App\Workflows\SupervisorModuleDispatcher;
use App\Workflows\WorkflowMetrics;
use DomainException;
use Illuminate\Auth\Access\Response;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Routing\Events\RouteMatched;
use Illuminate\Support\Facades\Context;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\URL;
use Illuminate\Support\ServiceProvider;
use professionalweb\IntegrationHub\Connections\ConnectionNetwork;
use professionalweb\IntegrationHub\Connections\ExternalConnection;
use professionalweb\IntegrationHub\IntegrationHubAggregation\Models\db\Aggregation;
use professionalweb\IntegrationHub\McpServer\Interfaces\WorkflowHost;
use professionalweb\IntegrationHub\Supervisor\Interfaces\Services\Dispatcher;
use professionalweb\IntegrationHub\Supervisor\Interfaces\Services\Supervisor;
use professionalweb\IntegrationHub\ValueMapper\Models\ValueMap;
use professionalweb\lms\Common\Abstractions\EntityRepository;
use professionalweb\lms\Common\Interfaces\Models\Model;
use professionalweb\lms\Common\Interfaces\Repositories\Repository;
use SocialiteProviders\Manager\SocialiteWasCalled;
use SocialiteProviders\VKontakte\VKontakteExtendSocialite;

class AppServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        if (interface_exists(WorkflowHost::class)) {
            $this->app->bind(WorkflowHost::class, McpWorkflows::class);
        }
        if (config('deployment.enabled')) {
            $this->app->extend(Dispatcher::class, fn () => $this->app->make(SupervisorModuleDispatcher::class));
            $this->app->extend(Supervisor::class, fn (Supervisor $supervisor) => new DeploymentSupervisor($supervisor, $this->app->make(ConveyorDeliveries::class)));
        }
        $this->app->singleton(ConnectionNetwork::class, fn () => new ConnectionNetwork(
            fn (string $owner): bool => in_array($owner, config('workflows.integration_operators'), true)
                || User::where('uuid', $owner)->where('can_use_own_connections', true)->exists()
        ));
        // The locked EventData contract still imports the shared model under its former LMS namespace.
        if (! interface_exists(Model::class)) {
            class_alias(\professionalweb\IntegrationHub\IntegrationHubCommon\Interfaces\Models\Model::class, Model::class);
        }
        if (! interface_exists(Repository::class)) {
            class_alias(\professionalweb\IntegrationHub\IntegrationHubDB\Interfaces\Repositories\Repository::class, Repository::class);
        }
        if (! class_exists(EntityRepository::class)) {
            class_alias(\professionalweb\IntegrationHub\IntegrationHubDB\Abstractions\EntityRepository::class, EntityRepository::class);
        }
    }

    public function boot(): void
    {
        Gate::define('view-system-metrics', fn (User $user): bool => in_array($user->uuid, config('metrics.admins'), true));
        if (config('metrics.enabled')) {
            $this->app->singleton(WorkflowMetrics::class);
            $this->app->singleton(Monitoring::class);
            $this->app->make(WorkflowMetrics::class)->listen();
            Queue::looping(fn () => app(Monitoring::class)->heartbeat());
        }

        $primarySite = parse_url(config('app.url'), PHP_URL_HOST);
        $sites = [$primarySite, ...config('app.host_aliases')];
        Route::pattern('hubSite', implode('|', array_map(fn (string $host): string => preg_quote($host), $sites)));
        URL::defaults(['hubSite' => $primarySite]);
        Event::listen(RouteMatched::class, function (RouteMatched $event) use ($primarySite): void {
            // Use the matched site for links, leaving only path parameters for controllers.
            URL::defaults(['hubSite' => $event->route->parameter('hubSite', $primarySite)]);
            $event->route->forgetParameter('hubSite');
        });

        Gate::define('manage-tariffs', fn (User $user): bool => in_array($user->uuid, config('billing.admins'), true));
        Gate::define('manage-workflow-templates', fn (User $user): bool => in_array($user->uuid, config('workflows.template_admins'), true));
        Gate::define('manage-integration-access', fn (User $user): bool => in_array($user->uuid, config('workflows.access_admins'), true));
        Gate::define('use-private-connection-endpoints', fn (User $user): bool => $user->can_use_own_connections
            || in_array($user->uuid, config('workflows.integration_operators'), true));
        Gate::define('contact-connection', function (User $user, ExternalConnection $connection): Response {
            if ($connection->owner_id !== $user->uuid) {
                return Response::denyAsNotFound();
            }
            try {
                app(ConnectionNetwork::class)->assertAllowed($connection);
            } catch (DomainException $exception) {
                return Response::deny($exception->getMessage());
            }

            return Response::allow();
        });
        $this->app['events']->listen(SocialiteWasCalled::class, VKontakteExtendSocialite::class);
        foreach ([ValueMap::class, Aggregation::class] as $model) {
            if (! class_exists($model)) {
                continue;
            }
            $model::addGlobalScope('workflowOwner', function (Builder $query): void {
                if ($owner = Context::getHidden('workflow_owner')) {
                    $query->where('owner_id', $owner);
                }
            });
            $model::creating(function ($record): void {
                if ($owner = Context::getHidden('workflow_owner')) {
                    $record->owner_id = $owner;
                }
            });
        }
    }
}
