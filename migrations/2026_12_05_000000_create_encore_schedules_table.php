<?php

declare(strict_types=1);

use Flarum\Database\Migration;
use Illuminate\Database\Schema\Blueprint;

// Laravel names every index and foreign key here (with the table prefix): never name one by hand.
return Migration::createTable('encore_schedules', function (Blueprint $table): void {
    $table->increments('id');
    // The moderator who made it; the schedule outlives their account.
    $table->unsignedInteger('user_id')->nullable();
    // Who the discussions are posted as. Gone = the schedule stops with an error.
    $table->unsignedInteger('author_id')->nullable();

    $table->string('title', 200);
    $table->mediumText('body');
    // JSON list of tag ids.
    $table->string('tag_ids', 1000)->default('[]');

    // once, daily, weekly, monthly, interval
    $table->string('frequency', 16);
    $table->unsignedSmallInteger('interval_days')->nullable();
    // ISO days, 1 = Monday ... 7 = Sunday, comma-separated.
    $table->string('weekdays', 20)->nullable();
    $table->unsignedTinyInteger('month_day')->nullable();
    $table->string('time_of_day', 5);
    $table->string('timezone', 64);
    $table->date('starts_on');
    $table->date('ends_on')->nullable();
    $table->unsignedInteger('max_runs')->nullable();
    $table->unsignedInteger('run_count')->default(0);

    $table->boolean('sticky')->default(false);
    $table->boolean('locked')->default(false);
    $table->boolean('unsticky_previous')->default(false);
    $table->boolean('lock_previous')->default(false);
    $table->boolean('is_paused')->default(false);

    // UTC. Null = finished (or nothing left to post).
    $table->dateTime('next_run_at')->nullable()->index();
    $table->dateTime('last_run_at')->nullable();
    $table->unsignedInteger('last_discussion_id')->nullable();
    $table->string('last_error', 500)->nullable();

    $table->dateTime('created_at');
    $table->dateTime('updated_at');

    $table->foreign('user_id')->references('id')->on('users')->nullOnDelete();
    $table->foreign('author_id')->references('id')->on('users')->nullOnDelete();
    $table->foreign('last_discussion_id')->references('id')->on('discussions')->nullOnDelete();
});
