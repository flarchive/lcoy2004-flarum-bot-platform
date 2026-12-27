<?php

declare(strict_types=1);

namespace Lcoy\BotPlatform\Tests\Unit;

use Carbon\Carbon;
use Flarum\User\User;
use FoF\Terms\Policy;
use FoF\Terms\Repositories\PolicyRepository;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Model;
use Lcoy\BotPlatform\Bot\BotAccountService;
use Lcoy\BotPlatform\Bot\BotPolicyAcceptance;
use Lcoy\BotPlatform\Event\Listener\PolicySaved;
use Lcoy\BotPlatform\Tests\Support\ArraySettings;
use Lcoy\BotPlatform\Tests\Support\DatabaseTestCase;

/**
 * FoF Terms 强制条款自动接受：注册、启动补偿、条款变更、执行前自愈。
 */
final class BotPolicyAcceptanceTest extends DatabaseTestCase
{
    private FakePolicyRepository $repo;
    private ArraySettings $settings;
    private BotPolicyAcceptance $terms;

    protected function setUp(): void
    {
        parent::setUp();

        Model::resolveConnection()->getSchemaBuilder()->create('fof_terms_policy_user', function ($table): void {
            $table->unsignedInteger('user_id');
            $table->unsignedInteger('policy_id');
            $table->dateTime('accepted_at')->nullable();
            $table->boolean('is_accepted')->default(false);
            $table->primary(['user_id', 'policy_id']);
        });

        $this->repo = new FakePolicyRepository();
        $this->settings = new ArraySettings();
        $this->terms = new BotPolicyAcceptance($this->repo, $this->settings);
    }

    public function test_accept_for_accepts_only_mandatory_policies(): void
    {
        $this->repo->policies = [
            $this->fakePolicy(1, false, '2025-01-01 00:00:00'),
            $this->fakePolicy(2, true, '2025-01-01 00:00:00'),
        ];

        $user = $this->makeUser(42);
        $this->terms->acceptFor($user);

        self::assertSame([['user' => 42, 'policy' => 1]], $this->repo->accepted);
        self::assertSame(1, $this->pivotCount());
    }

    public function test_ensure_for_accepts_missing_and_outdated_mandatory_policies(): void
    {
        $this->repo->policies = [
            $this->fakePolicy(1, false, '2025-01-01 00:00:00'),
            $this->fakePolicy(2, false, '2025-06-01 00:00:00'),
            $this->fakePolicy(3, true, '2025-01-01 00:00:00'),
        ];

        $this->insertPivot(42, 1, '2025-02-01 00:00:00', true);
        $this->insertPivot(42, 2, '2025-01-01 00:00:00', true);
        $this->insertPivot(42, 3, '2024-01-01 00:00:00', false);

        $this->makeBot(42);
        $user = $this->makeUser(42);
        $this->terms->ensureFor($user);

        self::assertSame([['user' => 42, 'policy' => 2]], $this->repo->accepted);
        self::assertSame('2025-02-01 00:00:00', $this->pivotAcceptedAt(42, 1), '已满足的条款不应重复写入');
        self::assertSame(0, $this->pivotIsAccepted(42, 3), '可选条款不应被强制接受');
    }

    public function test_ensure_for_treats_unaccepted_mandatory_row_as_missing(): void
    {
        $this->repo->policies = [
            $this->fakePolicy(1, false, '2025-01-01 00:00:00'),
        ];
        $this->insertPivot(42, 1, '2025-02-01 00:00:00', false);

        $this->makeBot(42);
        $this->terms->ensureFor($this->makeUser(42));

        self::assertSame([['user' => 42, 'policy' => 1]], $this->repo->accepted);
        self::assertSame(1, $this->pivotIsAccepted(42, 1));
    }

    public function test_ensure_for_skips_when_up_to_date(): void
    {
        $this->repo->policies = [
            $this->fakePolicy(1, false, '2025-01-01 00:00:00'),
        ];
        $this->insertPivot(42, 1, '2025-01-01 00:00:00', true);

        $this->makeBot(42);
        $this->terms->ensureFor($this->makeUser(42));

        self::assertSame([], $this->repo->accepted);
    }

    public function test_ensure_for_ignores_non_bot_users(): void
    {
        $this->repo->policies = [
            $this->fakePolicy(1, false, '2025-01-01 00:00:00'),
        ];

        $this->terms->ensureFor($this->makeUser(44));

        self::assertSame([], $this->repo->accepted);
        self::assertSame(0, $this->pivotCount());
    }

    public function test_first_sync_reconciles_missing_policies_for_existing_bots_only(): void
    {
        $this->makeBot(42);
        $this->makeBot(43);
        $this->makeUser(44);

        $this->repo->policies = [
            $this->fakePolicy(1, false, '2025-01-01 00:00:00'),
            $this->fakePolicy(2, false, null),
        ];
        // 42 已全部满足；43 完全没有记录；44 不是机器人。
        $this->insertPivot(42, 1, '2025-02-01 00:00:00', true);
        $this->insertPivot(42, 2, '2025-02-01 00:00:00', true);

        $this->terms->reconcileIfNeeded();

        self::assertSame([
            ['user' => 43, 'policy' => 1],
            ['user' => 43, 'policy' => 2],
        ], $this->repo->accepted);
        self::assertSame(2, $this->pivotCountForUser(43));
        self::assertSame(0, $this->pivotCountForUser(44), '非机器人用户不应被写入条款接受记录');
    }

    public function test_reconcile_if_needed_scans_only_before_first_sync_marker(): void
    {
        $this->makeBot(42);
        $this->repo->policies = [
            $this->fakePolicy(1, false, '2025-01-01 00:00:00'),
        ];

        $this->terms->reconcileIfNeeded();
        self::assertCount(1, $this->repo->accepted);
        self::assertNotSame('', $this->settings->get(BotPolicyAcceptance::SYNC_SETTING));

        // 已有同步标记后启动阶段零额外扫描；即使记录被清理也由执行前 ensureFor 自愈。
        Model::resolveConnection()->table('fof_terms_policy_user')->delete();
        $this->terms->reconcileIfNeeded();
        self::assertCount(1, $this->repo->accepted);

        // 条款变更不依赖启动扫描，而是由 PolicySaved 监听器主动刷新（见下个测试）。
        $this->repo->policies = [
            $this->fakePolicy(1, false, '2025-06-01 00:00:00'),
        ];
        $this->terms->reconcileIfNeeded();
        self::assertCount(1, $this->repo->accepted);
    }

    public function test_handle_policy_changed_clears_cache_and_reconciles_outdated_bots(): void
    {
        $this->makeBot(42);
        $this->repo->policies = [
            $this->fakePolicy(1, false, '2025-01-01 00:00:00'),
        ];
        $this->insertPivot(42, 1, '2025-02-01 00:00:00', true);
        $oldFingerprint = $this->settings->get(BotPolicyAcceptance::SYNC_SETTING);

        // 模拟管理员把条款更新到新版本：旧接受记录过期。
        $this->repo->policies = [
            $this->fakePolicy(1, false, '2025-06-01 00:00:00'),
        ];

        (new PolicySaved($this->terms))->handle($this->repo->policies[0]);

        self::assertSame(1, $this->repo->cleared, '必须先清 FoF Terms 条款缓存再重读');
        self::assertSame([['user' => 42, 'policy' => 1]], $this->repo->accepted);
        self::assertGreaterThanOrEqual('2025-06-01', substr((string) $this->pivotAcceptedAt(42, 1), 0, 10));
        self::assertNotSame($oldFingerprint, $this->settings->get(BotPolicyAcceptance::SYNC_SETTING));
    }

    public function test_service_without_fof_terms_is_safe_noop(): void
    {
        $terms = new BotPolicyAcceptance(null, $this->settings);
        $user = $this->makeUser(42);

        $terms->acceptFor($user);
        $terms->ensureFor($user);
        $terms->reconcileIfNeeded();
        $terms->handlePolicyChanged();

        self::assertSame(0, $this->pivotCount());
    }

    public function test_resolve_actor_heals_missing_policy_acceptance_before_authorization(): void
    {
        $this->makeBot(42);
        $this->repo->policies = [
            $this->fakePolicy(1, false, '2025-01-01 00:00:00'),
        ];

        $service = new BotAccountService($this->terms);
        [$actor, $reason] = $service->resolveActor(42);

        self::assertNull($reason);
        self::assertNotNull($actor);
        self::assertSame([['user' => 42, 'policy' => 1]], $this->repo->accepted, '解析 actor 时应自动补齐强制条款接受记录');
        self::assertSame(1, $this->pivotIsAccepted(42, 1));
    }

    private function fakePolicy(int $id, bool $optional, ?string $updatedAt): Policy
    {
        $policy = new Policy();
        $policy->forceFill([
            'id' => $id,
            'name' => 'Policy '.$id,
            'optional' => $optional,
            'terms_updated_at' => $updatedAt,
        ]);

        return $policy;
    }

    private function makeUser(int $userId): User
    {
        $connection = Model::resolveConnection();

        if (! $connection->table('users')->where('id', $userId)->exists()) {
            $connection->table('users')->insert([
                'id' => $userId,
                'username' => 'user'.$userId,
                'created_at' => '2026-01-01 00:00:00',
                'updated_at' => '2026-01-01 00:00:00',
            ]);
        }

        return User::findOrFail($userId);
    }

    private function insertPivot(int $userId, int $policyId, ?string $acceptedAt, bool $isAccepted): void
    {
        Model::resolveConnection()->table('fof_terms_policy_user')->insert([
            'user_id' => $userId,
            'policy_id' => $policyId,
            'accepted_at' => $acceptedAt,
            'is_accepted' => $isAccepted,
        ]);
    }

    private function pivotCount(): int
    {
        return Model::resolveConnection()->table('fof_terms_policy_user')->count();
    }

    private function pivotCountForUser(int $userId): int
    {
        return Model::resolveConnection()->table('fof_terms_policy_user')->where('user_id', $userId)->count();
    }

    private function pivotAcceptedAt(int $userId, int $policyId): ?string
    {
        return Model::resolveConnection()
            ->table('fof_terms_policy_user')
            ->where('user_id', $userId)
            ->where('policy_id', $policyId)
            ->value('accepted_at');
    }

    private function pivotIsAccepted(int $userId, int $policyId): int
    {
        return (int) Model::resolveConnection()
            ->table('fof_terms_policy_user')
            ->where('user_id', $userId)
            ->where('policy_id', $policyId)
            ->value('is_accepted');
    }
}

final class FakePolicyRepository extends PolicyRepository
{
    /** @var array<int, Policy> */
    public array $policies = [];

    /** @var array<int, array{user: int, policy: int}> */
    public array $accepted = [];

    public int $cleared = 0;

    public function __construct()
    {
    }

    public function all(): Collection
    {
        return new Collection($this->policies);
    }

    public function clearCache(): void
    {
        $this->cleared++;
    }

    public function accept(User $user, Policy $policy): void
    {
        $this->accepted[] = ['user' => (int) $user->id, 'policy' => (int) $policy->id];

        Model::resolveConnection()->table('fof_terms_policy_user')->updateOrInsert(
            ['user_id' => (int) $user->id, 'policy_id' => (int) $policy->id],
            ['accepted_at' => Carbon::now(), 'is_accepted' => true],
        );
    }
}
