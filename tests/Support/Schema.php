<?php

declare(strict_types=1);

namespace Lcoy\BotPlatform\Tests\Support;

use Illuminate\Database\Schema\Builder;

/**
 * 测试库结构：平台两张表 + users 的最小可用列集。
 * 与迁移保持同构（索引名一致），确保唯一约束行为与生产一致。
 */
final class Schema
{
    public static function install(Builder $schema): void
    {
        if (! $schema->hasTable('lcoy_bot_accounts')) {
            $schema->create('lcoy_bot_accounts', function ($table): void {
                $table->increments('id');
                $table->unsignedInteger('user_id');
                $table->boolean('is_enabled')->default(true);
                $table->integer('priority')->default(50);
                $table->text('persona')->nullable();
                $table->json('task_config')->nullable();
                $table->timestamps();
                $table->unique('user_id', 'lcoy_bot_accounts_user_unique');
            });
        }

        if (! $schema->hasTable('lcoy_bot_task_runs')) {
            $schema->create('lcoy_bot_task_runs', function ($table): void {
                $table->increments('id');
                $table->string('task_key', 100);
                $table->unsignedInteger('bot_user_id');
                $table->string('status', 12)->default('pending');
                $table->string('dedupe_key', 190);
                $table->dateTime('claimed_at')->nullable();
                $table->dateTime('started_at')->nullable();
                $table->dateTime('finished_at')->nullable();
                $table->unsignedTinyInteger('attempts')->default(0);
                $table->text('error')->nullable();
                $table->json('payload')->nullable();
                $table->json('context')->nullable();
                $table->timestamps();
                $table->unique('dedupe_key', 'lcoy_bot_runs_dedupe_unique');
                $table->index(['task_key', 'status'], 'lcoy_bot_runs_task_status');
                $table->index(['task_key', 'id'], 'lcoy_bot_runs_task_id');
                $table->index(['status', 'id'], 'lcoy_bot_runs_status_id');
                $table->index('updated_at', 'lcoy_bot_runs_updated');
            });
        }

        if (! $schema->hasTable('users')) {
            $schema->create('users', function ($table): void {
                $table->increments('id');
                $table->string('username', 100);
                $table->timestamps();
            });
        }

        // Bot 分组相关：只建测试需要的最小列集（与核心表结构同构）。
        if (! $schema->hasTable('groups')) {
            $schema->create('groups', function ($table): void {
                $table->increments('id');
                $table->string('name_singular', 100);
                $table->string('name_plural', 100);
                $table->string('color', 50)->nullable();
                $table->string('icon', 100)->nullable();
                $table->string('icon_image_path', 100)->nullable();
                $table->unsignedInteger('icon_image_scales')->default(1);
                $table->boolean('is_hidden')->default(false);
                $table->integer('position')->nullable();
                $table->timestamps();
            });
        }

        if (! $schema->hasTable('group_user')) {
            $schema->create('group_user', function ($table): void {
                $table->unsignedInteger('user_id');
                $table->unsignedInteger('group_id');
                $table->dateTime('created_at')->nullable();
                $table->primary(['user_id', 'group_id']);
            });
        }

        if (! $schema->hasTable('settings')) {
            $schema->create('settings', function ($table): void {
                $table->string('key', 100)->primary();
                $table->text('value')->nullable();
            });
        }
    }
}
