<?php

declare(strict_types=1);

namespace Worlds;

use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Routing\Events\RouteMatched;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Schema;
use Illuminate\Translation\FileLoader;
use Pterodactyl\Events\Extensions\ExtensionRemoving;
use Pterodactyl\Exceptions\Extensions\InvalidExtensionException;
use Pterodactyl\Extensions\ExtensionProvider;
use Pterodactyl\Services\Extensions\ExtensionSettingsDefinition;

final class WorldsProvider extends ExtensionProvider
{
    public function boot(): void
    {
        Named::orStop($this->id(), $this->extensionPath());
        $this->loadExtensionTranslations();
        // The sentences for the activity log of the panel, which only reads its own files.
        $loader = $this->app->make('translator')->getLoader();
        if ($loader instanceof FileLoader) {
            $loader->addPath($this->extensionPath('resources', 'activity'));
        }
        $say = fn (string $key): string => (string) trans("ext-worlds::settings.$key");
        $rights = ['view', 'switch', 'change', 'delete', 'download'];
        $this->registerPermissions($say('rights'), array_combine($rights, array_map(fn (string $right): string => $say("right_$right"), $rights)));
        $this->registerSettings(new ExtensionSettingsDefinition($this->settings(), Rules::form()));
        // Only for our own addresses: routes nobody asks for make every page of the panel slower.
        if (OwnRoutes::needed($this->id())) {
            $this->registerApiRoutes();
        }
        // After every other extension has started, so that ours stands in front: one that moves deleted files into a trash would take the folder along.
        $this->app->booted(function (): void {
            foreach (Closed::ACTIONS as $action) {
                $this->wrapAction($action, fn (object $inner): object => Closed::around($action, $inner));
            }
        });
        Event::listen(RouteMatched::class, Closed::download(...));
        // The panel takes away the files and the settings. Tables are ours to take, while the migrations are still here. What lies on a
        // server must not be forgotten with them: the owner is told first, with the one command.
        Event::listen(ExtensionRemoving::class, function (ExtensionRemoving $event): void {
            if ($event->manifest->id !== $this->id()) {
                return;
            }
            throw_if(Schema::hasTable('worldx_kept') && Kept::query()->exists(), InvalidExtensionException::class, trans('ext-worlds::ui.removing_kept'));
            rescue(fn () => $this->app->make('migrator')->reset([$this->extensionPath('database', 'migrations')]));
        });
        $this->registerCommands([ForgetCommand::class, FetchCommand::class]);
        $this->registerSchedule(function (Schedule $schedule): void {
            // Only when something waits, and what asks a node in the queue.
            $schedule->call(Work::wake(...))->everyMinute()->name('worlds:wake')->withoutOverlapping(5)->when(Work::lost(...));
            // A block that returns nothing: what dispatch() gives back is only sent when it is thrown away, which the schedule would do at its end.
            $schedule->call(function (): void {
                Round::dispatch();
            })->hourlyAt(53)->name('worlds:clean')->withoutOverlapping(30)->when(Cleaner::waits(...));
        });
    }
}
