<?php

declare(strict_types=1);

namespace Lcoy\BotPlatform\Tests\Unit;

use Flarum\Extension\ExtensionManager;
use Flarum\Http\ActorReference;
use Flarum\Http\RouteCollection;
use Flarum\Http\RouteCollectionUrlGenerator;
use Flarum\Http\UrlGenerator;
use Flarum\Settings\SettingsRepositoryInterface;
use Flarum\User\Access\AbstractPolicy;
use Flarum\User\Access\Gate;
use Flarum\User\Exception\PermissionDeniedException;
use Flarum\User\User;
use Illuminate\Container\Container;
use Illuminate\Support\Collection;
use Laminas\Diactoros\ServerRequest;
use Lcoy\BotPlatform\Action\BotAction;
use Lcoy\BotPlatform\Action\BotActionRegistry;
use Lcoy\BotPlatform\Action\Builtin\Byobu\ByobuActions;
use Lcoy\BotPlatform\Action\Builtin\Likes\LikesActions;
use Lcoy\BotPlatform\Action\Builtin\Messages\MessagesActions;
use Lcoy\BotPlatform\Action\Builtin\Tags\TagsActions;
use Lcoy\BotPlatform\Admin\AccountController;
use Lcoy\BotPlatform\Admin\AccountsController;
use Lcoy\BotPlatform\Admin\ActionsController;
use Lcoy\BotPlatform\Admin\Input;
use Lcoy\BotPlatform\Admin\Json;
use Lcoy\BotPlatform\Admin\ManualRunController;
use Lcoy\BotPlatform\Admin\PanelActionController;
use Lcoy\BotPlatform\Admin\PanelAssetController;
use Lcoy\BotPlatform\Admin\PanelController;
use Lcoy\BotPlatform\Admin\PanelRedirectController;
use Lcoy\BotPlatform\Admin\RunsController;
use Lcoy\BotPlatform\Admin\SettingsController;
use Lcoy\BotPlatform\Admin\StatsController;
use Lcoy\BotPlatform\Admin\TasksController;
use Lcoy\BotPlatform\Bot\BotRegistrar;
use Lcoy\BotPlatform\Job\BotDrainJob;
use Lcoy\BotPlatform\Task\TaskSourceResolver;
use PHPUnit\Framework\TestCase;

/**
 * 管理端安全与动作目录功能测试：
 *  - 全部管理控制器在进入业务逻辑前拒绝访客/普通用户（assertAdmin）；
 *  - 管理员可获取动作目录，内置 22 个动作及其来源信息完整。
 */
final class AdminSecurityTest extends TestCase
{
    protected function setUp(): void
    {
        User::setGate(new Gate(new Container(), [
            AbstractPolicy::GLOBAL => [AdminOnlyPolicy::class],
        ]));
    }

    public function test_all_admin_controllers_reject_guest_and_regular_user_before_handling(): void
    {
        $controllers = [
            AccountController::class,
            AccountsController::class,
            ActionsController::class,
            ManualRunController::class,
            PanelActionController::class,
            PanelAssetController::class,
            PanelController::class,
            PanelRedirectController::class,
            RunsController::class,
            SettingsController::class,
            StatsController::class,
            TasksController::class,
        ];

        foreach ([0, 2] as $userId) {
            $actor = new User();
            $actor->id = $userId;
            $actor->username = $userId === 0 ? 'guest' : 'user';

            $request = (new ServerRequest([], [], '/test', 'POST'))->withAttribute('actorReference', $this->actorReference($actor));

            foreach ($controllers as $class) {
                $controller = (new \ReflectionClass($class))->newInstanceWithoutConstructor();

                try {
                    $controller->handle($request);
                    self::fail(sprintf('%s 未在入口拒绝非管理员（userId=%d）', $class, $userId));
                } catch (PermissionDeniedException $e) {
                    self::assertInstanceOf(PermissionDeniedException::class, $e);
                }
            }
        }
    }

    public function test_admin_can_fetch_action_catalog_with_builtin_providers(): void
    {
        $stub = (new \ReflectionClass(BotAction::class))->newInstanceWithoutConstructor();

        $registry = new BotActionRegistry(
            [
                ['class' => TagsActions::class, 'priority' => 0, 'allowReserved' => true],
                ['class' => LikesActions::class, 'priority' => 0, 'allowReserved' => true],
                ['class' => MessagesActions::class, 'priority' => 0, 'allowReserved' => true],
                ['class' => ByobuActions::class, 'priority' => 0, 'allowReserved' => true],
            ],
            static fn (string $class): object => new $class($stub),
        );

        $extensions = $this->createStub(ExtensionManager::class);
        $extensions->method('getExtensions')->willReturn(new Collection());

        $controller = new ActionsController($registry, new TaskSourceResolver($extensions));

        $actor = new User();
        $actor->id = 1;
        $actor->username = 'admin';

        $request = (new ServerRequest([], [], '/api/bot-platform/actions', 'GET'))
            ->withAttribute('actorReference', $this->actorReference($actor));
        $response = $controller->handle($request);

        self::assertSame(200, $response->getStatusCode());

        $payload = json_decode((string) $response->getBody(), true, 512, JSON_THROW_ON_ERROR);

        self::assertSame(22, $payload['total']);
        self::assertCount(22, $payload['rows']);

        $byName = [];
        foreach ($payload['rows'] as $row) {
            $byName[$row['name']] = $row;
        }

        self::assertArrayHasKey('tags:list', $byName);
        self::assertSame('tags', $byName['tags:list']['group']);
        self::assertSame(
            'Lcoy\\BotPlatform\\Action\\Builtin\\Tags\\ListTagsAction',
            $byName['tags:list']['provider']
        );
        self::assertArrayHasKey('id', $byName['tags:list']['source']);
        self::assertIsString($byName['tags:list']['source']['title']);
        self::assertNotSame('', $byName['tags:list']['source']['title']);
    }

    public function test_panel_redirect_respects_configured_admin_path(): void
    {
        // 模拟子目录部署：admin 集合根地址带 /forum 前缀。
        $url = new class extends UrlGenerator {
            public function __construct()
            {
            }

            public function to(string $collection): RouteCollectionUrlGenerator
            {
                return new RouteCollectionUrlGenerator(
                    'https://example.test/forum/'.$collection,
                    new RouteCollection()
                );
            }
        };

        $controller = new PanelRedirectController($url);

        $actor = new User();
        $actor->id = 1;
        $actor->username = 'admin';

        $request = (new ServerRequest([], [], '/test', 'GET'))
            ->withAttribute('actorReference', $this->actorReference($actor));

        $response = $controller->handle($request);

        self::assertSame(302, $response->getStatusCode());
        self::assertSame(
            '/forum/admin#/extension/lcoy-bot-platform?tab=panel',
            $response->getHeaderLine('Location')
        );
    }

    public function test_settings_normalizes_and_validates_in_one_pass(): void
    {
        $controller = new SettingsController($this->createStub(SettingsRepositoryInterface::class));
        $normalize = new \ReflectionMethod($controller, 'normalize');

        [$normalized, $errors] = $normalize->invoke($controller, [
            'lcoy-bot-platform.tick.frequency' => '15min',
            'lcoy-bot-platform.tick.enabled' => 'false',
            'lcoy-bot-platform.events.ignore_bot_actors' => '1',
            'lcoy-bot-platform.runs.retention_days' => '30',
            'lcoy-bot-platform.stale.minutes' => ' 15 ',
            BotDrainJob::CONCURRENCY_KEY => '2',
        ]);

        self::assertSame([], $errors);
        self::assertSame('15min', $normalized['lcoy-bot-platform.tick.frequency']);
        self::assertFalse($normalized['lcoy-bot-platform.tick.enabled']);
        self::assertTrue($normalized['lcoy-bot-platform.events.ignore_bot_actors']);
        self::assertSame(30, $normalized['lcoy-bot-platform.runs.retention_days']);
        self::assertSame(15, $normalized['lcoy-bot-platform.stale.minutes']);
        self::assertSame(2, $normalized[BotDrainJob::CONCURRENCY_KEY]);

        [$normalized, $errors] = $normalize->invoke($controller, [
            'lcoy-bot-platform.tick.frequency' => '7min',
            'lcoy-bot-platform.tick.enabled' => 'maybe',
            'lcoy-bot-platform.runs.retention_days' => '3abc',
            BotDrainJob::CONCURRENCY_KEY => (string) (BotDrainJob::CONCURRENCY_MAX + 1),
        ]);

        self::assertSame([], $normalized);
        self::assertSame([
            'lcoy-bot-platform.tick.frequency',
            'lcoy-bot-platform.tick.enabled',
            'lcoy-bot-platform.runs.retention_days',
            BotDrainJob::CONCURRENCY_KEY,
        ], array_keys($errors));
    }

    public function test_admin_json_responses_are_not_cacheable(): void
    {
        $response = Json::respond(['ok' => true]);

        self::assertSame('no-store, private', $response->getHeaderLine('Cache-Control'));
        self::assertSame('nosniff', $response->getHeaderLine('X-Content-Type-Options'));
        self::assertSame('application/json; charset=utf-8', $response->getHeaderLine('Content-Type'));
    }

    public function test_input_rejects_non_scalar_values_strictly(): void
    {
        self::assertNull(Input::bool(null));
        self::assertNull(Input::bool([]));
        self::assertNull(Input::bool('maybe'));
        self::assertFalse(Input::bool('false'));
        self::assertTrue(Input::bool('1'));

        self::assertNull(Input::intInRange(null, 1));
        self::assertNull(Input::intInRange([], 1));
        self::assertNull(Input::intInRange(true, 1));
        self::assertNull(Input::intInRange(1.5, 1));
        self::assertNull(Input::intInRange('12abc', 1));
        self::assertSame(15, Input::intInRange(' 15 ', 1));
    }

    public function test_route_parameters_are_resolved_from_flarum_route_attributes(): void
    {
        $actor = new User();
        $actor->id = 1;
        $actor->username = 'admin';

        // DELETE /accounts/{userId}：Flarum 把路径参数放在 routeParameters 属性里。
        $registrar = $this->createStub(BotRegistrar::class);
        $registrar->method('deregister')->with(42)->willReturn('not found');

        $controller = new AccountController($registrar);

        $request = (new ServerRequest([], [], '/api/bot-platform/accounts/42', 'DELETE'))
            ->withAttribute('actorReference', $this->actorReference($actor))
            ->withAttribute('routeParameters', ['userId' => '42']);

        $response = $controller->handle($request);

        self::assertSame(404, $response->getStatusCode());
        self::assertStringContainsString('not found', (string) $response->getBody());

        // 面板静态资源：按 routeParameters 取 css/js，并保留长期私有缓存头。
        $asset = new PanelAssetController();
        $assetRequest = (new ServerRequest([], [], '/api/bot-platform/asset/js', 'GET'))
            ->withAttribute('actorReference', $this->actorReference($actor))
            ->withAttribute('routeParameters', ['asset' => 'js']);
        $assetResponse = $asset->handle($assetRequest);

        self::assertSame(200, $assetResponse->getStatusCode());
        self::assertSame('text/javascript; charset=utf-8', $assetResponse->getHeaderLine('Content-Type'));
        self::assertSame('private, max-age=31536000, immutable', $assetResponse->getHeaderLine('Cache-Control'));
        self::assertStringContainsString('window.__BP__', (string) $assetResponse->getBody());

        $badRequest = $assetRequest->withAttribute('routeParameters', ['asset' => 'foo']);
        self::assertSame(404, $asset->handle($badRequest)->getStatusCode());
    }

    private function actorReference(User $actor): ActorReference
    {
        $reference = new ActorReference();
        $reference->setActor($actor);

        return $reference;
    }
}

final class AdminOnlyPolicy extends AbstractPolicy
{
    public function can(User $actor, string $ability, string|object|null $instance): string
    {
        if ($ability === 'administrate' && (int) $actor->id === 1) {
            return $this->forceAllow();
        }

        return $this->forceDeny();
    }
}
