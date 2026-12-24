<?php

declare(strict_types=1);

namespace Igniter\Broadcast\Classes;

use Igniter\Admin\Classes\AdminController;
use Igniter\Broadcast\Http\Middleware\EnsureBroadcastingIsConfigured;
use Igniter\Broadcast\Models\Settings;
use Igniter\Flame\Support\Facades\Igniter;
use Igniter\Main\Classes\MainController;
use Igniter\System\Facades\Assets;
use Igniter\User\Facades\AdminAuth;
use Igniter\User\Facades\Auth;
use Illuminate\Broadcasting\BroadcastManager;
use Illuminate\Broadcasting\BroadcastServiceProvider;
use Illuminate\Contracts\Broadcasting\Broadcaster as BroadcasterContract;
use Illuminate\Contracts\Foundation\Application;
use Illuminate\Notifications\Events\NotificationSending;
use Illuminate\Queue\Events\JobProcessing;
use Illuminate\Queue\Jobs\SyncJob;
use Illuminate\Support\Facades\Broadcast;
use Illuminate\Support\Facades\Event;
use InvalidArgumentException;
use WeakMap;

class Manager
{
    /**
     * @var WeakMap<BroadcastManager, string> The broadcast settings each broadcast manager's drivers
     * were built with, so a manager that outlives the request is rebuilt when an admin changes them.
     */
    protected WeakMap $driverSettings;

    public function __construct()
    {
        $this->driverSettings = new WeakMap;
    }

    public function bindBroadcasts(array $broadcasts): void
    {
        foreach ($broadcasts as $eventCode => $broadcastClass) {
            $this->bindBroadcast($eventCode, $broadcastClass);
        }
    }

    public function bindBroadcast($eventCode, $broadcastClass): void
    {
        Event::listen($eventCode, function() use ($broadcastClass): void {
            if ($this->applySettings()) {
                $this->dispatch($broadcastClass, func_get_args());
            }
        });
    }

    public function register(Application $app): void
    {
        $app->resolving(BroadcastManager::class, function(): void {
            if (Igniter::hasDatabase() && Settings::isConfigured()) {
                $this->applyConnectionsConfigValues();
            }
        });
    }

    /**
     * Admins can configure, change or clear the broadcast settings at any time, so everything
     * is registered here and each use checks the settings of the current request. Long-running
     * workers such as Octane boot once, so checking them at boot would keep the boot-time state.
     */
    public function boot(Application $app): void
    {
        if (!Igniter::hasDatabase()) {
            return;
        }

        $this->bindBroadcasts(Settings::findEventBroadcasts());

        // Notifications broadcast themselves, also in requests that load no page, such as API calls.
        Event::listen(NotificationSending::class, function(NotificationSending $event): void {
            if ($event->channel === 'broadcast') {
                $this->applySettings();
            }
        });

        // Queued broadcasts are sent by a job of their own, in a worker that keeps its broadcaster
        // between jobs (see the Octane audit, QW-03). A broadcaster not made yet gets the current
        // settings when it is, and sync jobs run in the request or job that dispatched them.
        Event::listen(JobProcessing::class, function(JobProcessing $event): void {
            if (!$event->job instanceof SyncJob && app()->resolved(BroadcastManager::class)) {
                $this->applySettings();
            }
        });

        if (!$app->providerIsLoaded(BroadcastServiceProvider::class)) {
            Broadcast::routes(['middleware' => ['web', EnsureBroadcastingIsConfigured::class]]);
        }

        AdminController::extend(function(AdminController $controller): void {
            $controller->bindEvent('controller.beforeRemap', function() use ($controller): void {
                if ($this->applySettings()) {
                    $this->addAssetsToController($controller);
                }
            });
        });

        MainController::extend(function(MainController $controller): void {
            $controller->bindEvent('controller.beforeRemap', function() use ($controller): void {
                if ($this->applySettings()) {
                    $this->addAssetsToController($controller);
                }
            });
        });
    }

    /**
     * Apply the current broadcast settings to this request's configuration and rebuild the
     * broadcaster when they differ from the ones it was built with. Returns whether
     * broadcasting is configured.
     */
    public function applySettings(): bool
    {
        if (!Igniter::hasDatabase() || !Settings::isConfigured()) {
            return false;
        }

        $this->applyConnectionsConfigValues();

        $broadcastManager = resolve(BroadcastManager::class);
        $broadcastManager->setApplication(app());

        $defaultConnection = config('broadcasting.default');
        $fingerprint = md5(serialize([$defaultConnection, config('broadcasting.connections.'.$defaultConnection)]));
        if (($this->driverSettings[$broadcastManager] ?? null) !== $fingerprint) {
            $broadcastManager->forgetDrivers();
            app()->forgetInstance(BroadcasterContract::class);
            $this->driverSettings[$broadcastManager] = $fingerprint;
            $this->registerChannels();
        }

        return true;
    }

    /**
     * Register the user channels on the current broadcaster, and let other extensions register
     * theirs: a rebuilt broadcaster starts without the channels registered on the one before.
     */
    protected function registerChannels(): void
    {
        Broadcast::channel(
            'admin.users.{userId}',
            fn($user, $userId): bool => (int)$user->user_id === (int)$userId, ['guards' => ['web', 'igniter-admin']],
        );

        Broadcast::channel(
            'main.users.{userId}',
            fn($user, $userId): bool => (int)$user->customer_id === (int)$userId, ['guards' => ['web', 'igniter-customer']],
        );

        Event::dispatch('igniter.broadcast.registerChannels');
    }

    public function dispatch($broadcastClass, $params = [])
    {
        if (!class_exists($broadcastClass)) {
            throw new InvalidArgumentException(sprintf("Event broadcast class '%s' not found.", $broadcastClass));
        }

        return Event::dispatch(new $broadcastClass(...$params));
    }

    /**
     * @param $controller \Igniter\Admin\Classes\AdminController|\Igniter\Main\Classes\MainController
     */
    protected function addAssetsToController($controller)
    {
        $channelName = null;
        if ($controller instanceof AdminController && AdminAuth::isLogged()) {
            $channelName = AdminAuth::user()->receivesBroadcastNotificationsOn();
        } elseif ($controller instanceof MainController && Auth::isLogged()) {
            $channelName = Auth::user()->receivesBroadcastNotificationsOn();
        }

        Assets::putJsVars(['broadcast' => [
            'driver' => config('broadcasting.default'),
            'pusherKey' => config('broadcasting.connections.pusher.key'),
            'pusherCluster' => config('broadcasting.connections.pusher.options.cluster'),
            'pusherEncrypted' => config('broadcasting.connections.pusher.options.encrypted'),
            'pusherAuthUrl' => url('broadcasting/auth'),
            'pusherUserChannel' => $channelName,
            'reverbKey' => config('broadcasting.connections.reverb.key'),
            'reverbHost' => config('broadcasting.connections.reverb.options.host'),
            'reverbPort' => config('broadcasting.connections.reverb.options.port'),
            'reverbForceTLS' => config('broadcasting.connections.reverb.options.useTLS'),
        ]]);

        $controller->addJs('igniter.broadcast::/js/vendor.js', 'broadcast-vendor-js');
        $controller->addJs('igniter.broadcast::/js/broadcast.js', 'broadcast-js');
    }

    protected function applyConnectionsConfigValues(): void
    {
        config()->set('broadcasting.default', Settings::get('provider', 'pusher'));

        $pusherConfig = config('broadcasting.connections.pusher');
        config()->set('broadcasting.connections.pusher', array_merge($pusherConfig, array_filter([
            'app_id' => Settings::get('app_id'),
            'key' => Settings::get('key'),
            'secret' => Settings::get('secret'),
            'options' => [
                'cluster' => Settings::get('cluster'),
                'useTLS' => (bool)Settings::get('encrypted'),
            ],
        ])));

        $reverbConfig = config('broadcasting.connections.reverb');
        config()->set('broadcasting.connections.reverb', array_merge($reverbConfig, array_filter([
            'app_id' => Settings::get('reverb_app_id'),
            'key' => Settings::get('reverb_key'),
            'secret' => Settings::get('reverb_secret'),
            'options' => [
                'host' => Settings::get('reverb_host', 'localhost'),
                'port' => Settings::get('reverb_port', 443),
                'scheme' => Settings::get('reverb_scheme', 'https'),
                'useTLS' => Settings::get('reverb_scheme') === 'https',
            ],
        ])));

        $ablyConfig = config('broadcasting.connections.ably', ['driver' => 'ably']);
        config()->set('broadcasting.connections.ably', array_merge($ablyConfig, array_filter([
            'key' => Settings::get('ably_key'),
        ])));
    }
}
