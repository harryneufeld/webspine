<?php
declare(strict_types=1);
require_once __DIR__.'/bootstrap.php';
return new class implements \Webspine\Contracts\Plugin {
    public function register(\Webspine\App $app): void {
        $app->services->set(\Webspine\Uploads\Uploads::class, new \Webspine\Uploads\UploadStore($app->root));
        $app->hooks->on('cli.register', static fn(\Webspine\ConsoleCommands $commands) => \Webspine\Uploads\UploadCommands::register($commands, $app));
    }
};
