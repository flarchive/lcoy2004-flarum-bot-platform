<?php

declare(strict_types=1);

namespace Lcoy\BotPlatform\Tests\Unit;

use Lcoy\BotPlatform\Action\ActionInputValidator;
use Lcoy\BotPlatform\Action\BotActionFailed;
use PHPUnit\Framework\TestCase;

/**
 * 扩展动作输入校验器：类型归一、默认值、约束与错误聚合。
 */
final class ActionInputValidatorTest extends TestCase
{
    private ActionInputValidator $validator;

    protected function setUp(): void
    {
        $this->validator = new ActionInputValidator();
    }

    public function test_applies_defaults_and_normalizes_scalars(): void
    {
        $result = $this->validator->validate('blog:post.create', [
            'title' => ['type' => 'string', 'required' => true],
            'status' => ['type' => 'select', 'enum' => ['draft', 'published'], 'default' => 'draft'],
            'views' => ['type' => 'integer', 'min' => 0, 'max' => 100],
            'score' => ['type' => 'number', 'min' => 0.5, 'max' => 10],
            'pinned' => ['type' => 'boolean', 'default' => false],
            'tagIds' => ['type' => 'array', 'default' => []],
            'extra' => ['type' => 'unknown-type'],
        ], [
            'title' => 'Hello',
            'views' => ' 42 ',
            'score' => '9.5',
            'pinned' => true,
            'tagIds' => [1, 2],
            'extra' => new \stdClass(),
        ]);

        self::assertSame('Hello', $result['title']);
        self::assertSame('draft', $result['status']);
        self::assertSame(42, $result['views']);
        self::assertSame(9.5, $result['score']);
        self::assertTrue($result['pinned']);
        self::assertSame([1, 2], $result['tagIds']);
        // 未知类型平台不拦截，原样透传给扩展自校验。
        self::assertInstanceOf(\stdClass::class, $result['extra']);
        self::assertArrayNotHasKey('missingOptional', $result);
    }

    public function test_defaults_go_through_validation_and_normalization(): void
    {
        $result = $this->validator->validate('demo:defaults', [
            'limit' => ['type' => 'integer', 'min' => 1, 'max' => 10, 'default' => ' 5 '],
            'enabled' => ['type' => 'boolean', 'default' => true],
            'status' => ['type' => 'select', 'enum' => ['draft', 'published'], 'default' => 'draft'],
        ], []);

        self::assertSame(5, $result['limit']);
        self::assertTrue($result['enabled']);
        self::assertSame('draft', $result['status']);
    }

    public function test_invalid_or_required_null_default_is_rejected(): void
    {
        try {
            $this->validator->validate('demo:bad-default', [
                'limit' => ['type' => 'integer', 'min' => 1, 'default' => 'oops'],
                'required' => ['type' => 'string', 'required' => true, 'default' => null],
            ], []);

            self::fail('不合法的默认值也必须被校验拦截');
        } catch (BotActionFailed $e) {
            $message = $e->getMessage();

            self::assertStringContainsString('参数 limit 必须是 integer 类型', $message);
            self::assertStringContainsString('参数 required 不能为空', $message);
        }
    }

    public function test_integer_enum_matches_after_cast(): void
    {
        $result = $this->validator->validate('demo:enum', [
            'level' => ['type' => 'integer', 'enum' => [1, 2, 3]],
        ], ['level' => '2']);

        self::assertSame(2, $result['level']);
    }

    public function test_string_min_max_use_multibyte_length(): void
    {
        $result = $this->validator->validate('demo:text', [
            'summary' => ['type' => 'text', 'min' => 2, 'max' => 4],
        ], ['summary' => '中文标题']);

        self::assertSame('中文标题', $result['summary']);
    }

    public function test_aggregates_all_validation_errors(): void
    {
        try {
            $this->validator->validate('demo:bad', [
                'title' => ['type' => 'string', 'required' => true],
                'views' => ['type' => 'integer', 'min' => 1, 'max' => 10],
                'status' => ['type' => 'select', 'enum' => ['draft', 'published']],
                'content' => ['type' => 'text', 'required' => true],
                'flag' => ['type' => 'boolean'],
            ], [
                'views' => 11,
                'status' => 'archived',
                'content' => null,
                'flag' => 'yes',
            ]);

            self::fail('校验失败必须抛出 BotActionFailed');
        } catch (BotActionFailed $e) {
            $message = $e->getMessage();

            self::assertStringContainsString('demo:bad', $message);
            self::assertStringContainsString('缺少必填参数 title', $message);
            self::assertStringContainsString('参数 views 不能大于 10', $message);
            self::assertStringContainsString('参数 status 必须是以下值之一：draft/published', $message);
            self::assertStringContainsString('参数 content 不能为空', $message);
            self::assertStringContainsString('参数 flag 必须是 boolean 类型', $message);
        }
    }

    public function test_rejects_invalid_types_and_numeric_strings(): void
    {
        try {
            $this->validator->validate('demo:types', [
                'count' => ['type' => 'integer'],
                'ratio' => ['type' => 'number'],
                'items' => ['type' => 'array'],
                'tag' => ['type' => 'string'],
            ], [
                'count' => '12abc',
                'ratio' => 'abc',
                'items' => 'not-array',
                'tag' => 123,
            ]);

            self::fail('类型不符必须抛出 BotActionFailed');
        } catch (BotActionFailed $e) {
            $message = $e->getMessage();

            self::assertStringContainsString('参数 count 必须是 integer 类型', $message);
            self::assertStringContainsString('参数 ratio 必须是 number 类型', $message);
            self::assertStringContainsString('参数 items 必须是 array 类型', $message);
            self::assertStringContainsString('参数 tag 必须是 string 类型', $message);
        }
    }

    public function test_ignores_malformed_schema_entries_and_accepts_empty_schema(): void
    {
        $result = $this->validator->validate('demo:empty', [
            '' => ['type' => 'string'],
            0 => ['type' => 'string'],
            'broken' => 'not-an-array',
        ], ['anything' => 'kept']);

        self::assertSame(['anything' => 'kept'], $result);
        self::assertSame(['a' => 1], $this->validator->validate('demo:no-schema', [], ['a' => 1]));
    }
}
