<?php declare(strict_types=1);

namespace ESolution\LaravelLokiLogging\Console;

use ElgiborSolution\Support\Console\InstallsPackage;
use Illuminate\Console\Command;

class InstallCommand extends Command
{
    use InstallsPackage;

    protected $signature = 'loki:install {--force : Overwrite already published files}';

    protected $description = 'Publish config/loki.php and print the next setup steps';

    public function handle(): int
    {
        $this->publishTags(['loki-config']);
        $this->nextSteps([
            "Add a channel to config/logging.php: 'loki' => ['driver' => 'monolog', 'handler' => ESolution\\LaravelLokiLogging\\L3Logger::class], and add 'loki' to your stack channel",
            "Schedule the buffer push in routes/console.php: Schedule::command('loki:persist')->everyMinute();",
            'Set LOG_SERVER (and LOG_USERNAME / LOG_PASSWORD if your Loki needs basic auth) in .env',
        ]);

        return self::SUCCESS;
    }
}
