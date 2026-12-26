<?php

declare(strict_types=1);

namespace Lcoy\BotPlatform\Tests\Unit;

use Flarum\User\Access\AbstractPolicy;
use Flarum\User\Access\Gate;
use Flarum\User\User;
use Illuminate\Container\Container;
use Lcoy\BotPlatform\Action\BotAction;
use Lcoy\BotPlatform\Action\BotActionRegistry;
use Lcoy\BotPlatform\Action\Builtin\BuiltinAction;
use Lcoy\BotPlatform\Action\Builtin\Byobu\ByobuActions;
use Lcoy\BotPlatform\Action\Builtin\Likes\LikesActions;
use Lcoy\BotPlatform\Action\Builtin\Messages\MessagesActions;
use Lcoy\BotPlatform\Action\Builtin\Tags\TagsActions;
use Lcoy\BotPlatform\Contracts\ActionContext;
use PHPUnit\Framework\TestCase;
use Psr\Log\AbstractLogger;

/**
 * 内置适配（第二期）：tags / likes / messages / byobu 以优先级 0 注册，
 * 目录可发现、调用正确委托 BotAction，且可被第三方更高优先级覆盖。
 */
final class BuiltinActionsTest extends TestCase
{
    protected function setUp(): void
    {
        User::setGate(new Gate(new Container(), [
            AbstractPolicy::GLOBAL => [BuiltinAllowPolicy::class],
        ]));
    }

    public function test_builtin_providers_register_all_actions(): void
    {
        $log = new BuiltinLogger();
        $registry = $this->registry($this->builtinEntries(), $this->fake(), $log);

        $expected = [
            'tags:discussion.set',
            'tags:discussion.add',
            'tags:discussion.remove',
            'tags:discussion.list',
            'tags:list',
            'tags:search',
            'tags:find',
            'tags:discussion.byTag',
            'likes:post.like',
            'messages:direct.send',
            'messages:dialog.start',
            'messages:dialog.send',
            'messages:dialog.list',
            'messages:dialog.find',
            'messages:dialog.messages',
            'messages:dialog.markRead',
            'byobu:discussion.start',
            'byobu:discussion.list',
            'byobu:discussion.recipients',
            'byobu:recipients.add',
            'byobu:recipients.remove',
            'byobu:discussion.makePublic',
        ];

        self::assertSame($expected, array_keys($registry->all()));
        self::assertSame([], $log->warnings);
        self::assertCount(22, $registry->descriptors());

        $groups = array_values(array_unique(array_column($registry->descriptors(), 'group')));
        self::assertSame(['tags', 'likes', 'messages', 'byobu'], $groups);
    }

    public function test_builtin_actions_delegate_to_bot_action(): void
    {
        $fake = $this->fake();
        $registry = $this->registry($this->builtinEntries(), $fake, new BuiltinLogger());
        $actor = $this->actor();

        $registry->call($actor, 'tags:discussion.set', [
            'discussionId' => '5',
            'tagIds' => [1, 'news'],
        ]);

        $registry->call($actor, 'tags:search', ['query' => '公告']);

        $registry->call($actor, 'likes:post.like', ['postId' => 9]);

        $registry->call($actor, 'messages:dialog.send', [
            'dialogId' => 3,
            'content' => '你好',
        ]);

        $registry->call($actor, 'byobu:discussion.start', [
            'title' => '私密主题',
            'content' => '正文',
            'userIds' => [2],
        ]);

        self::assertSame('tagDiscussion', $fake->calls[0]['method']);
        self::assertSame($actor, $fake->calls[0]['args'][0]);
        self::assertSame(5, $fake->calls[0]['args'][1]);
        self::assertSame([1, 'news'], $fake->calls[0]['args'][2]);

        // default 生效：limit = 20
        self::assertSame('searchTags', $fake->calls[1]['method']);
        self::assertSame('公告', $fake->calls[1]['args'][1]);
        self::assertSame(20, $fake->calls[1]['args'][2]);

        // default 生效：liked = true
        self::assertSame('likePost', $fake->calls[2]['method']);
        self::assertSame(9, $fake->calls[2]['args'][1]);
        self::assertTrue($fake->calls[2]['args'][2]);

        self::assertSame('sendDialogMessage', $fake->calls[3]['method']);
        self::assertSame(3, $fake->calls[3]['args'][1]);
        self::assertSame('你好', $fake->calls[3]['args'][2]);

        self::assertSame('startPrivateDiscussion', $fake->calls[4]['method']);
        self::assertSame('私密主题', $fake->calls[4]['args'][1]);
        self::assertSame('正文', $fake->calls[4]['args'][2]);
        self::assertSame([2], $fake->calls[4]['args'][3]);
        self::assertSame([], $fake->calls[4]['args'][4]);
    }

    public function test_third_party_can_override_builtin_action_with_higher_priority(): void
    {
        $log = new BuiltinLogger();
        $fake = $this->fake();
        $entries = array_merge(
            $this->builtinEntries(),
            [['class' => CustomTagsListAction::class, 'priority' => 100, 'allowReserved' => false]]
        );

        $registry = $this->registry($entries, $fake, $log);

        $handler = $registry->get('tags:list');
        self::assertInstanceOf(CustomTagsListAction::class, $handler);

        $result = $registry->call($this->actor(), 'tags:list');
        self::assertSame('custom-tags-list', $result);

        self::assertNotEmpty($log->warnings);
        self::assertStringContainsString('覆盖', $log->warnings[0]);
    }

    public function test_extender_accepts_provider_classes(): void
    {
        $container = new Container();
        $container->singleton('lcoy.bot-platform.action-handlers', fn (): array => []);

        (new \Lcoy\BotPlatform\Extend\BotActions())->add(TagsActions::class)->extend($container);

        $entries = $container->make('lcoy.bot-platform.action-handlers');

        self::assertCount(1, $entries);
        self::assertSame(TagsActions::class, $entries[0]['class']);
        self::assertSame(100, $entries[0]['priority']);
        self::assertFalse($entries[0]['allowReserved']);
    }

    public function test_provider_returning_non_handler_is_skipped(): void
    {
        $log = new BuiltinLogger();
        $registry = new BotActionRegistry(
            [[
                'class' => MixedProvider::class,
                'priority' => 0,
                'allowReserved' => true,
            ]],
            static fn (string $class) => new $class(),
            $log,
        );

        self::assertSame(['provider:ok'], array_keys($registry->all()));
        self::assertNotEmpty($log->warnings);
    }

    /**
     * @return array<int, array{class: class-string, priority: int, allowReserved: bool}>
     */
    private function builtinEntries(): array
    {
        return [
            ['class' => TagsActions::class, 'priority' => 0, 'allowReserved' => true],
            ['class' => LikesActions::class, 'priority' => 0, 'allowReserved' => true],
            ['class' => MessagesActions::class, 'priority' => 0, 'allowReserved' => true],
            ['class' => ByobuActions::class, 'priority' => 0, 'allowReserved' => true],
        ];
    }

    private function registry(array $entries, RecordingBotAction $fake, BuiltinLogger $log): BotActionRegistry
    {
        return new BotActionRegistry(
            $entries,
            static fn (string $class): object => new $class($fake),
            $log,
        );
    }

    private function fake(): RecordingBotAction
    {
        return new RecordingBotAction();
    }

    private function actor(): User
    {
        $actor = new User();
        $actor->id = 7;
        $actor->username = 'bot7';

        return $actor;
    }
}

final class CustomTagsListAction extends BuiltinAction
{
    public function name(): string
    {
        return 'tags:list';
    }

    public function describe(): array
    {
        return ['label' => '第三方标签列表', 'group' => 'tags'];
    }

    public function handle(User $actor, array $input, ActionContext $context): mixed
    {
        return 'custom-tags-list';
    }
}

final class MixedProvider implements \Lcoy\BotPlatform\Contracts\BotActionProvider
{
    public function handlers(): array
    {
        return [
            new class implements \Lcoy\BotPlatform\Contracts\BotActionHandler {
                public function name(): string
                {
                    return 'provider:ok';
                }

                public function describe(): array
                {
                    return ['label' => 'OK'];
                }

                public function handle(User $actor, array $input, ActionContext $context): mixed
                {
                    return 'ok';
                }
            },
            'not-a-handler',
        ];
    }
}

final class RecordingBotAction extends BotAction
{
    /** @var array<int, array{method: string, args: array<int, mixed>}> */
    public array $calls = [];

    public function __construct()
    {
    }

    public function tagDiscussion(User $actor, int $discussionId, array $tagIds): array
    {
        return $this->record(__FUNCTION__, $actor, $discussionId, $tagIds);
    }

    public function addTags(User $actor, int $discussionId, array $tagIds): array
    {
        return $this->record(__FUNCTION__, $actor, $discussionId, $tagIds);
    }

    public function removeTags(User $actor, int $discussionId, array $tagIds): array
    {
        return $this->record(__FUNCTION__, $actor, $discussionId, $tagIds);
    }

    public function discussionTags(User $actor, int $discussionId): ?array
    {
        return $this->record(__FUNCTION__, $actor, $discussionId);
    }

    public function listTags(User $actor, array $queryParams = []): array
    {
        return $this->record(__FUNCTION__, $actor, $queryParams);
    }

    public function searchTags(User $actor, string $query, int $limit = 20): array
    {
        return $this->record(__FUNCTION__, $actor, $query, $limit);
    }

    public function findTag(User $actor, int|string $tag): ?array
    {
        return $this->record(__FUNCTION__, $actor, $tag);
    }

    public function discussionsByTag(User $actor, string $tagSlug, array $queryParams = []): array
    {
        return $this->record(__FUNCTION__, $actor, $tagSlug, $queryParams);
    }

    public function likePost(User $actor, int $postId, bool $liked = true): array
    {
        return $this->record(__FUNCTION__, $actor, $postId, $liked);
    }

    public function sendDirectMessage(User $actor, int $userId, string $content): array
    {
        return $this->record(__FUNCTION__, $actor, $userId, $content);
    }

    public function startDialog(User $actor, array $userIds, string $content, array $groupIds = []): array
    {
        return $this->record(__FUNCTION__, $actor, $userIds, $content, $groupIds);
    }

    public function sendDialogMessage(User $actor, int $dialogId, string $content): array
    {
        return $this->record(__FUNCTION__, $actor, $dialogId, $content);
    }

    public function listDialogs(User $actor, array $queryParams = []): array
    {
        return $this->record(__FUNCTION__, $actor, $queryParams);
    }

    public function findDialog(User $actor, int $dialogId, array $include = []): ?array
    {
        return $this->record(__FUNCTION__, $actor, $dialogId, $include);
    }

    public function dialogMessages(User $actor, int $dialogId, array $queryParams = []): array
    {
        return $this->record(__FUNCTION__, $actor, $dialogId, $queryParams);
    }

    public function markDialogRead(User $actor, int $dialogId): array
    {
        return $this->record(__FUNCTION__, $actor, $dialogId);
    }

    public function startPrivateDiscussion(
        User $actor,
        string $title,
        string $content,
        array $userIds = [],
        array $groupIds = [],
    ): array {
        return $this->record(__FUNCTION__, $actor, $title, $content, $userIds, $groupIds);
    }

    public function privateDiscussions(User $actor, array $queryParams = []): array
    {
        return $this->record(__FUNCTION__, $actor, $queryParams);
    }

    public function discussionRecipients(User $actor, int $discussionId): ?array
    {
        return $this->record(__FUNCTION__, $actor, $discussionId);
    }

    public function addPrivateRecipients(User $actor, int $discussionId, array $userIds = [], array $groupIds = []): array
    {
        return $this->record(__FUNCTION__, $actor, $discussionId, $userIds, $groupIds);
    }

    public function removePrivateRecipients(User $actor, int $discussionId, array $userIds = [], array $groupIds = []): array
    {
        return $this->record(__FUNCTION__, $actor, $discussionId, $userIds, $groupIds);
    }

    public function makeDiscussionPublic(User $actor, int $discussionId, array $tagIds = []): array
    {
        return $this->record(__FUNCTION__, $actor, $discussionId, $tagIds);
    }

    /**
     * @return array{method: string}
     */
    private function record(string $method, mixed ...$args): array
    {
        $this->calls[] = ['method' => $method, 'args' => $args];

        return ['method' => $method];
    }
}

final class BuiltinAllowPolicy extends AbstractPolicy
{
    public function can(User $actor, string $ability, string|object|null $instance): string
    {
        return $this->forceAllow();
    }
}

final class BuiltinLogger extends AbstractLogger
{
    /** @var array<int, string> */
    public array $warnings = [];

    public function log($level, string|\Stringable $message, array $context = []): void
    {
        if ($level === 'warning') {
            $this->warnings[] = (string) $message;
        }
    }
}
