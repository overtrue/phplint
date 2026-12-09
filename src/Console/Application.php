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

namespace Overtrue\PHPLint\Console;

use Overtrue\PHPLint\Cache;
use Overtrue\PHPLint\Command\InvokableCommand;
use Overtrue\PHPLint\Configuration\LintCommandInput;
use Overtrue\PHPLint\Configuration\OptionDefinition;
use Overtrue\PHPLint\Configuration\Resolver\ArgumentResolverInterface;
use Overtrue\PHPLint\Environment\ModeEnum;
use Overtrue\PHPLint\Event\EventAwareInterface;
use Overtrue\PHPLint\Event\EventAwareTrait;
use Overtrue\PHPLint\Extension\CacheManager;
use Overtrue\PHPLint\Extension\ExtensionEnum;
use Overtrue\PHPLint\Extension\ExtensionInterface;
use Overtrue\PHPLint\Helper\VarDumpHelper;
use Overtrue\PHPLint\Metadata\ApplicationVersion;
use Overtrue\PHPLint\Metadata\ConfigurationSettings;
use Overtrue\PHPLint\Metadata\Metadata;
use Overtrue\PHPLint\Metadata\MetadataCollection;
use Overtrue\PHPLint\Runtime\ConsoleApplicationRunner;

use Psr\Log\LoggerAwareInterface;
use Psr\Log\LoggerAwareTrait;
use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;

use Symfony\Component\Cache\Adapter\NullAdapter;
use Symfony\Component\Console\Application as BaseApplication;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Command\Command as SymfonyCommand;
use Symfony\Component\Console\Command\HelpCommand;
use Symfony\Component\Console\Command\ListCommand;
use Symfony\Component\Console\ConsoleEvents;
use Symfony\Component\Console\Event\ConsoleCommandEvent;
use Symfony\Component\Console\Event\ConsoleErrorEvent;
use Symfony\Component\Console\Exception\CommandNotFoundException;
use Symfony\Component\Console\Helper\FormatterHelper;
use Symfony\Component\Console\Helper\HelperSet;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;
use Symfony\Component\EventDispatcher\EventDispatcher;
use Symfony\Component\EventDispatcher\EventSubscriberInterface;
use Symfony\Component\Stopwatch\Stopwatch;
use Symfony\Contracts\EventDispatcher\EventDispatcherInterface;

use ReflectionException;
use Throwable;

use function class_exists;
use function in_array;
use function json_encode;
use function sprintf;

/**
 * @author Overtrue
 * @author Laurent Laville (since v9.0)
 */
final class Application extends BaseApplication implements
    ApplicationInterface,
    LoggerAwareInterface,
    EventAwareInterface,
    EventSubscriberInterface
{
    use LoggerAwareTrait;
    use EventAwareTrait;

    private ArgumentResolverInterface $argumentResolver;

    private EventDispatcherInterface $dispatcher;

    private ?Stopwatch $stopwatch = null;

    private ?MetadataCollection $metadataCollection = null;

    public function __construct(
        private readonly ConsoleApplicationRunner $runner,
        LoggerInterface $logger,
    ) {
        parent::__construct();

        $this->setLogger($logger);

        $envName = $runner::getEnvName();
        $envConfig = $runner::getEnvConfig();
        $defaultFallback = $envConfig->getDefaultFallback($envName);

        if ($envConfig->get('dump', $defaultFallback)) {
            $this->getHelperSet()->set(new VarDumpHelper($logger));
        }

        $this->dispatcher = new EventDispatcher();
        $this->dispatcher->addSubscriber($this);
        // mandatory because $dispatcher instance of BaseApplication is private
        // and native getDispatcher() method is only available with release 8.1.0 of Symfony/Console
        $this->setDispatcher($this->dispatcher);
    }

    /**
     * Equivalent to setArgumentResolver() on Symfony 8.1 Console Component with compatible contract
     */
    public function setArgResolver(ArgumentResolverInterface $argumentResolver): void
    {
        $this->argumentResolver = $argumentResolver;
    }

    public function setMetadata(MetadataCollection $metadataCollection): void
    {
        $this->metadataCollection = $metadataCollection;
    }

    /**
     * @throws ReflectionException
     */
    public function addCommand(callable|SymfonyCommand $command): SymfonyCommand
    {
        if (!$command instanceof SymfonyCommand) {
            $code = $command;
            $command = new SymfonyCommand();
            $invokableCommand = new InvokableCommand($command, $code, $this->argumentResolver);
            $command->setName($invokableCommand->getName());
            $command->setDescription($invokableCommand->getDescription());
            $command->setCode($invokableCommand);

            $definition = $command->getDefinition();
            // mandatory, otherwise arguments and options of the $command won't be added
            $invokableCommand->configure($definition);
        }
        parent::addCommand($command);
        return $command;
    }

    public function getLongVersion(): string
    {
        /** @var ApplicationVersion $applicationVersion */
        $applicationVersion = $this->metadataCollection->getMetadata(ApplicationVersion::class);
        return $applicationVersion->getLongVersion();
    }

    public function getLogger(): LoggerInterface
    {
        if (null === $this->logger) {
            return new NullLogger();
        }
        return $this->logger;
    }

    public function getCache(): Cache
    {
        $runner = $this->getRunner();
        $plugins = $runner::getAllowedPlugins();

        if (in_array(ExtensionEnum::CACHE_MANAGER->value, $plugins, true)) {
            $cache = CacheManager::getCacheInstance();
        } else {
            $cache = new Cache(new NullAdapter());
        }

        return $cache;
    }

    public function getProfiler(): ?Stopwatch
    {
        return $this->stopwatch;
    }

    /**
     * Officially introduced with version 8.1 of Symfony Console Component
     * @link https://github.com/symfony/console/blob/2b468472ec5d0e4acbe00f97e62f6cd552509894/Application.php#L115-L118
     */
    public function getDispatcher(): EventDispatcherInterface
    {
        return $this->dispatcher;
    }

    public function getMetadata(array $settings = []): MetadataCollection
    {
        $metadataCollection =  $this->metadataCollection ?? new MetadataCollection(
            Metadata::applicationVersion(),
        );
        if (!empty($settings)) {
            $envConfig = $this->getRunner()->getEnvConfig();
            $settings['mode'] = $envConfig->get('mode', ModeEnum::OFF->value);
            $metadataCollection->add(Metadata::configurationSettings($settings));
        }
        return $metadataCollection;
    }

    public function getRunner(): ConsoleApplicationRunner
    {
        return $this->runner;
    }

    public static function getSubscribedEvents(): array
    {
        return [
            ConsoleEvents::COMMAND => ['initialize', 200],
            ConsoleEvents::ERROR => 'error',
        ];
    }

    public function run(?InputInterface $input = null, ?OutputInterface $output = null): int
    {
        $runner = $this->getRunner();

        if (!$runner::hasMode(ModeEnum::LEGACY)) {
            $name = $this->getCommandName($input);

            if (null === $name) {
                return parent::run($input, $output);
            }

            try {
                $this->find($name);
            } catch (CommandNotFoundException $e) {
                $envConfig = $runner::getEnvConfig();
                $envName = $runner::getEnvName();
                $defaultFallback = $envConfig->getDefaultFallback($envName);

                $logger = $this->getLogger();
                $logger->warning(
                    $e->getMessage(),
                    [
                        '__section__' => SectionEnum::COMMAND->label(),
                        '__style__' => SectionEnum::COMMAND->value,
                    ]
                );

                $reasons = [];
                $reasons[] = sprintf(
                    'You are currently in "%s" mode.',
                    $envConfig->get('mode', $defaultFallback)
                );
                $reasons[] = 'Consider to specify explicitly the "lint" command.';
                $reasons[] = 'Consider to activate the "legacy" mode if you do not want to specify the "lint" command.';

                $io = new SymfonyStyle($input, $output);

                $io->caution(
                    sprintf(
                        'Could not execute command "%s".' . "\n\n" .
                        'Possible reasons:' . "\n" .
                        '  • ' . implode("\n  • ", $reasons),
                        $input,
                    )
                );

                return Command::FAILURE;
            }
        }

        return parent::run($input, $output);
    }

    /**
     * @throws ReflectionException
     * @throws Throwable
     */
    protected function doRunCommand(Command $command, InputInterface $input, OutputInterface $output): int
    {
        $runner = $this->getRunner();
        $extensions = $runner::getAllowedPlugins();

        $this->loadPlugins($extensions, $command);

        return parent::doRunCommand($command, $input, $output);
    }

    /**
     * @internal For debugging purpose only, until 9.8.0-rc.1 was released
     */
    public function error(ConsoleErrorEvent $event): void
    {
        $this->describeEvent($event);

        if (!$this->getHelperSet()->has('var_dumper')) {
            return;
        }

        /** @var VarDumpHelper $helper */
        $helper = $this->getHelperSet()->get('var_dumper');
        $helper->dump($event);
    }

    public function initialize(ConsoleCommandEvent $event): void
    {
        $this->describeEvent($event);

        $command = $event->getCommand();
        $input  = $event->getInput();

        /** @var InvokableCommand|null $invokableCommand */
        $invokableCommand = $command->getCode();
        $parameters = $invokableCommand?->getArguments($input) ?? [];

        /** @var LintCommandInput|null $userInput */
        $userInput = $parameters['userInput'] ?? null;
        if (null === $userInput) {
            return;
        }

        $masterSettings = $this->metadataCollection->getMetadata(ConfigurationSettings::class);
        if (null === $masterSettings) {
            return;
        }

        $settings = json_decode($masterSettings->describe('value'), true);

        foreach ($input->getOptions() as $key => $value) {
            if (null === $value) {
                continue;
            }
            if (false === $value) {
                $option = $command->getDefinition()->getOption($key);
                if (!$option->acceptValue() && !$option->isNegatable()) {
                    // An absent switch must preserve the value from the configuration file.
                    continue;
                }
            }
            if (in_array(
                $key,
                [OptionDefinition::CONFIGURATION, OptionDefinition::NO_CONFIGURATION]
            )) {
                // skip option that cannot be overridden, because already resolved by the Application Runner
                continue;
            }
            $settings[$key] = $value;
        }

        if (!empty($userInput->sourcePath)) {
            $settings[OptionDefinition::PATH] = $userInput->sourcePath;
        }
        $settings[OptionDefinition::EXCLUDE] = $userInput->excludePath;
        $settings[OptionDefinition::FILE_EXTENSIONS] = $userInput->fileExtensions;
        $settings[OptionDefinition::JOBS] = $userInput->parallelJob;
        $settings[OptionDefinition::WARNING] = $userInput->showWarning;
        $settings[OptionDefinition::OPTION_MEMORY_LIMIT] = $userInput->memoryLimit;
        $settings[OptionDefinition::IGNORE_EXIT_CODE] = $userInput->ignoreExitCode;
        $settings[OptionDefinition::DRY_RUN] = $userInput->dryRun;

        $metadataCollection = $this->getMetadata($settings);
        $metadataCollection->describe($this->getLogger());
    }

    protected function getDefaultCommands(): array
    {
        return [new HelpCommand(), new ListCommand()];
    }

    protected function getDefaultHelperSet(): HelperSet
    {
        return new HelperSet([
            new FormatterHelper(),
        ]);
    }

    /**
     * @throws ReflectionException
     */
    private function loadPlugins(array $extensions, SymfonyCommand $command): void
    {
        $dispatcher = $this->getDispatcher();
        $logger = $this->getLogger();

        $message = sprintf(
            '<comment>%s</comment> %s',
            'The "{command}" command load the following extensions',
            ': {extensions}'
        );

        $logger->notice(
            $message,
            [
                '__section__' => SectionEnum::COMMAND->label(),
                '__style__' => SectionEnum::COMMAND->value,
                'command' => $command->getName(),
                'extensions' => json_encode($extensions),
            ]
        );

        // loads all valid extension on fly, invalid ones will be reported by the Console ArgumentResolver component
        foreach ($extensions as $extensionName) {
            $extension = ExtensionEnum::factory($extensionName);

            if ($extensionName === ExtensionEnum::PROFILE_MANAGER->value && class_exists(Stopwatch::class)) {
                $this->stopwatch = new Stopwatch(true);
            }

            if ($extension instanceof LoggerAwareInterface) {
                $extension->setLogger($logger);
            }

            if ($extension instanceof EventSubscriberInterface
                && $dispatcher instanceof \Symfony\Component\EventDispatcher\EventDispatcherInterface
            ) {
                $dispatcher->addSubscriber($extension);
            }

            if ($extension instanceof ExtensionInterface) {
                $definition = $command->getDefinition();
                // adds new options defined by this $extension to the current $command
                foreach ($extension::getDefinition()->getOptions() as $option) {
                    if (!$definition->hasOption($option->getName())) {
                        $definition->addOption($option);
                    }
                }
                $command->setDefinition($definition);
            }
        }
    }
}
