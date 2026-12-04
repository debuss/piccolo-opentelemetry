<?php declare(strict_types=1);

use Piccolo\Application;
use Tests\Fixtures\{BoomHandler, HelloHandler, MissingHandler, PostHandler};

return static function (Application $app): void {
    $app->get('/hello', HelloHandler::class, 'hello');
    $app->get('/boom', BoomHandler::class, 'boom');
    $app->get('/api/missing', MissingHandler::class, 'missing');
    $app->get('/posts/{id:\d+}', PostHandler::class, 'post');
};
