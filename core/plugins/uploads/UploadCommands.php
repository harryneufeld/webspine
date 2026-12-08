<?php
declare(strict_types=1);
namespace Webspine\Uploads;
use Webspine\{App,ConsoleCommands,Request};

final class UploadCommands {
    public static function register(ConsoleCommands $commands, App $app): void {
        foreach ([
            'install'=>['Explicitly install private upload storage',0,0,''],
            'status'=>['Show stored upload counts, sizes and expiry',0,0,''],
            'health'=>['Check upload retention and PHP upload settings',0,0,''],
            'prune'=>['Delete expired uploads, stray files and old deletion log rows',0,0,''],
            'list'=>['List uploads kept for one reference',1,1,'<ref>'],
            'erase'=>['Delete all uploads kept for one reference',1,1,'<ref>'],
        ] as $name => [$description, $min, $max, $arguments]) {
            $commands->register('uploads:'.$name, $description, static fn(array $args): int => self::run($app, $name, $args), $min, $max, $arguments);
        }
    }
    private static function run(App $app, string $command, array $args): int {
        $store = $app->services->get(Uploads::class);
        $result = match ($command) {
            'install'=>(static function () use ($store): array { $store->install(); return ['installed'=>true]; })(),
            'status'=>$store->diagnostics(),
            'health'=>$store->health(Request::uploadLimit($app->config)),
            'prune'=>$store->prune(),
            'list'=>array_map(static fn(StoredUpload $upload): array => $upload->toArray(), $store->forRef($args[0])),
            'erase'=>['erased'=>$store->erase($args[0])],
        };
        echo json_encode($result, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR)."\n";
        return $command === 'health' && !$result['ok'] ? 1 : 0;
    }
}
