<?php

declare(strict_types=1);

/*
 * This file is part of the overtrue/phplint package
 *
 * (c) overtrue
 *
 * This source file is subject to the MIT license that is bundled
 * with this source code in the file LICENSE.
 */

namespace Overtrue\PHPLint\Tests\EndToEnd;

use Overtrue\PHPLint\Command\InvokableCommand;
use Overtrue\PHPLint\Command\LintCommand;
use Overtrue\PHPLint\Configuration\OptionDefinition;
use Overtrue\PHPLint\Environment\EnvConfig;
use Overtrue\PHPLint\Process\LintProcess;
use Overtrue\PHPLint\Runtime\ConsoleApplicationRunner;
use Overtrue\PHPLint\Tests\TestCase;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\RequiresPhp;
use Psr\Log\NullLogger;
use Symfony\Component\Console\Input\ArrayInput;
use Symfony\Component\Console\Tester\CommandTester;
use Symfony\Component\Finder\SplFileInfo;

use function bin2hex;
use function dirname;
use function file_put_contents;
use function mkdir;
use function random_bytes;
use function rmdir;
use function sys_get_temp_dir;
use function unlink;

use const PHP_BINARY;

/**
 * @author Laurent Laville
 * @since Release 9.0.0
 */
#[CoversClass(LintCommand::class)]
#[CoversClass(LintProcess::class)]
final class LintCommandTest extends TestCase
{
    private ?CommandTester $commandTester;

    private InvokableCommand $invokableCommand;

    protected function setUp(): void
    {
        parent::setUp();

        $application = $this->getApplication();

        $command = $application->find('lint');
        $command->mergeApplicationDefinition();

        $this->invokableCommand = $command->getCode();

        $this->commandTester = new CommandTester($command);
    }

    protected function tearDown(): void
    {
        $this->commandTester = null;
    }

    public function testLintDirectoryWithoutConfigurationAndCache(): void
    {
        $arguments = [
            OptionDefinition::PATH => [__DIR__],
            '--' . OptionDefinition::NO_CONFIGURATION => true,
        ];

        $this->commandTester->execute($arguments);

        $this->assertCount(
            2,
            $this->invokableCommand->getCode()->getResults()->getMisses()
        );
    }

    #[RequiresPhp('>= 8.3.0')]
    public function testSyntaxErrorIsNotReportedForFileWithNameContainedInTheBrokenOne(): void
    {
        $directory = sys_get_temp_dir() . '/phplint-' . bin2hex(random_bytes(8));
        mkdir($directory);
        file_put_contents($directory . '/a.php', "<?php\necho 1;\n");
        file_put_contents($directory . '/data.php', "<?php\necho (;\n");

        try {
            // Not through the command: `--jobs` is limited to 1 without "fidry/cpu-core-counter"
            $process = new LintProcess(
                [PHP_BINARY, '-d display_errors=On', '-l', '-n', $directory . '/a.php', $directory . '/data.php']
            );
            $process->run();

            $valid = $process->getItem(new SplFileInfo($directory . '/a.php', '', 'a.php'));
            $broken = $process->getItem(new SplFileInfo($directory . '/data.php', '', 'data.php'));

            $this->assertFalse($valid->hasSyntaxError());
            $this->assertTrue($broken->hasSyntaxError());
        } finally {
            unlink($directory . '/a.php');
            unlink($directory . '/data.php');
            rmdir($directory);
        }
    }

    public function testLintSyntaxErrorFileWithoutConfigurationAndCache(): void
    {
        $arguments = [
            OptionDefinition::PATH => [dirname(__DIR__) . '/fixtures/syntax_error.php'],
            '--' . OptionDefinition::NO_CONFIGURATION => true,
        ];

        $this->commandTester->execute($arguments);

        $this->assertCount(
            1,
            $this->invokableCommand->getCode()->getResults()->getErrors()
        );
    }

    public function testNoCacheFromConfigurationFile(): void
    {
        $input = new ArrayInput([
            'command' => 'lint',
            '--configuration' => dirname(__DIR__) . '/Configuration/custom.yaml',
            '--cache-adapter' => 'array',
            'path' => [__FILE__],
        ]);

        $runner = new ConsoleApplicationRunner(new NullLogger(), new EnvConfig(), $input);
        $application = $runner->getApplication();
        $application->setAutoExit(false);

        $this->assertSame(0, $runner->run());
        $this->assertFalse($application->getCache()->hasItem(__FILE__));
    }
}
