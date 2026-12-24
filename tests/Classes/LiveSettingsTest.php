<?php

declare(strict_types=1);

namespace Igniter\Broadcast\Tests\Classes;

use Igniter\Admin\Classes\AdminController;
use Igniter\Broadcast\Classes\Manager;
use Igniter\Broadcast\Models\Settings;
use Igniter\Broadcast\Tests\TestBroadcastEvent;
use Igniter\Main\Classes\MainController;
use Igniter\System\Facades\Assets;
use Igniter\User\Models\User;
use Illuminate\Broadcasting\BroadcastEvent;
use Illuminate\Broadcasting\BroadcastManager;
use Illuminate\Contracts\Queue\Job;
use Illuminate\Http\Request;
use Illuminate\Notifications\Events\NotificationSending;
use Illuminate\Notifications\Notification;
use Illuminate\Queue\Events\JobProcessing;
use Illuminate\Queue\Jobs\SyncJob;
use Illuminate\Support\Facades\Broadcast;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Queue;
use Mockery;

/**
 * Admins change the broadcast settings while the application runs. Long-running workers
 * such as Octane boot once, so each change has to apply from the next request on.
 */
beforeEach(function(): void {
    // Model events are registered once per process, but each test has its own application.
    Settings::flushEventListeners();
    Settings::clearInternalCache();
});

function endRequestAndStartNext(): void
{
    app()->instance('request', Request::create('/'));
}

function configurePusher(string $key): void
{
    Settings::set(['provider' => 'pusher', 'app_id' => '123', 'key' => $key, 'secret' => 'secret']);
}

it('broadcasts with the settings changed in a later request', function(): void {
    Event::fake([TestBroadcastEvent::class]);
    resolve(Manager::class)->bindBroadcast('igniter.broadcast.testEvent', TestBroadcastEvent::class);

    configurePusher('first-key');
    endRequestAndStartNext();

    Event::dispatch('igniter.broadcast.testEvent');
    $first = resolve(BroadcastManager::class)->connection();

    expect($first->getPusher()->getSettings()['auth_key'])->toBe('first-key');

    configurePusher('second-key');
    endRequestAndStartNext();

    Event::dispatch('igniter.broadcast.testEvent');
    $second = resolve(BroadcastManager::class)->connection();

    expect($second->getPusher()->getSettings()['auth_key'])->toBe('second-key')
        ->and($second->getChannels()->keys()->all())->toContain('admin.users.{userId}', 'main.users.{userId}');

    Event::assertDispatchedTimes(TestBroadcastEvent::class, 2);
});

it('lets other extensions register their channels each time the broadcaster is rebuilt', function(): void {
    Event::listen('igniter.broadcast.registerChannels', function(): void {
        Broadcast::channel('author.extension.{id}', fn(): bool => true);
    });

    foreach (['first-key', 'second-key'] as $key) {
        configurePusher($key);
        endRequestAndStartNext();
        resolve(Manager::class)->applySettings();

        $broadcaster = resolve(BroadcastManager::class)->connection();
        expect($broadcaster->getPusher()->getSettings()['auth_key'])->toBe($key)
            ->and($broadcaster->getChannels()->keys()->all())->toContain('author.extension.{id}');
    }
});

it('broadcasts notifications with the settings changed in a later request', function(): void {
    Queue::fake();
    $user = User::factory()->create();
    $notification = new class extends Notification
    {
        public function via(object $notifiable): array
        {
            return ['broadcast'];
        }

        public function toArray(object $notifiable): array
        {
            return ['message' => 'Assigned to you'];
        }
    };

    // The application booted without broadcast settings, and no page is loaded in these requests.
    foreach (['first-key', 'second-key'] as $key) {
        configurePusher($key);
        endRequestAndStartNext();

        $user->notifyNow($notification);

        expect(config('broadcasting.default'))->toBe('pusher')
            ->and(resolve(BroadcastManager::class)->connection()->getPusher()->getSettings()['auth_key'])->toBe($key);
    }

    Queue::assertPushed(BroadcastEvent::class, 2);
});

it('sends queued broadcasts with the settings changed since the last job', function(string $job, string $expectedKey): void {
    configurePusher('first-key');
    resolve(Manager::class)->applySettings();
    $key = fn(): string => resolve(BroadcastManager::class)->connection()->getPusher()->getSettings()['auth_key'];

    expect($key())->toBe('first-key');

    // Changed by another process, while the worker waits for its next job.
    $settings = ['provider' => 'pusher', 'app_id' => '123', 'key' => 'second-key', 'secret' => 'secret'];
    DB::table('extension_settings')->where('item', 'igniter_broadcast_settings')->update(['data' => json_encode($settings)]);
    app()->forgetScopedInstances();

    Event::dispatch(new JobProcessing('database', Mockery::mock($job, ['payload' => []])));

    expect($key())->toBe($expectedKey);
})->with([
    'queued job' => [Job::class, 'second-key'],
    'sync job' => [SyncJob::class, 'first-key'],
]);

it('applies the settings only to notifications that are broadcast', function(): void {
    configurePusher('first-key');
    endRequestAndStartNext();

    expect(Event::until(new NotificationSending(new User, new Notification, 'database')))->toBeNull()
        ->and(config('broadcasting.connections.pusher.key'))->not->toBe('first-key')
        ->and(Event::until(new NotificationSending(new User, new Notification, 'broadcast')))->toBeNull()
        ->and(config('broadcasting.connections.pusher.key'))->toBe('first-key');
});

it('adds the broadcast assets once configured after boot and stops when cleared', function(): void {
    // The application booted without broadcast settings.
    configurePusher('first-key');
    endRequestAndStartNext();

    $broadcastVars = 0;
    Assets::shouldReceive('putJsVars')->andReturnUsing(function(array $vars) use (&$broadcastVars): void {
        $broadcastVars += array_key_exists('broadcast', $vars) ? 1 : 0;
    });
    Assets::shouldReceive('addJs');

    (new AdminController)->fireEvent('controller.beforeRemap');

    $added = $broadcastVars;
    expect($added)->toBeGreaterThan(0);

    // Switched to a provider that has no keys yet.
    Settings::set(['provider' => 'reverb']);
    endRequestAndStartNext();

    (new AdminController)->fireEvent('controller.beforeRemap');

    expect($broadcastVars)->toBe($added);
});

it('adds the broadcast assets to storefront pages only while configured', function(): void {
    $broadcastVars = 0;
    Assets::shouldReceive('putJsVars')->andReturnUsing(function(array $vars) use (&$broadcastVars): void {
        $broadcastVars += array_key_exists('broadcast', $vars) ? 1 : 0;
    });
    Assets::shouldReceive('addJs');

    $controller = new MainController;
    $controller->fireEvent('controller.beforeRemap');
    expect($broadcastVars)->toBe(0);

    configurePusher('first-key');
    endRequestAndStartNext();

    $controller->fireEvent('controller.beforeRemap');
    expect($broadcastVars)->toBeGreaterThan(0);
});

it('answers the broadcasting auth route only while configured', function(): void {
    $this->post('broadcasting/auth')->assertNotFound();

    configurePusher('first-key');
    endRequestAndStartNext();

    $this->post('broadcasting/auth')->assertForbidden();
});
