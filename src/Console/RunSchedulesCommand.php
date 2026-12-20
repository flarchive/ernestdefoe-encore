<?php

declare(strict_types=1);

namespace ErnestDefoe\Encore\Console;

use ErnestDefoe\Encore\Run;
use ErnestDefoe\Encore\Runner;
use Flarum\Console\AbstractCommand;

/** `encore:run`: posts every schedule slot that has come due. The scheduler runs it every minute. */
class RunSchedulesCommand extends AbstractCommand
{
    public function __construct(private readonly Runner $runner)
    {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this->setName('encore:run')->setDescription('Post the scheduled discussions that are due.');
    }

    protected function fire(): int
    {
        $runs = $this->runner->tick();

        foreach ($runs as $run) {
            $this->info(sprintf(
                'Encore: schedule %d slot %s %s%s',
                $run->schedule_id,
                $run->slot_key,
                $run->status,
                $run->status === Run::POSTED ? ' (discussion '.$run->discussion_id.')' : ': '.$run->message
            ));
        }

        return 0;
    }
}
