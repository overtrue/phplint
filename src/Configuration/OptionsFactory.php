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

namespace Overtrue\PHPLint\Configuration;

use Overtrue\PHPLint\Output\ConsoleOutput;

use Symfony\Component\OptionsResolver\Options as SymfonyOptions;
use Symfony\Component\OptionsResolver\OptionsResolver;

use function array_keys;
use function in_array;
use function intval;
use function is_array;

/**
 * @author Laurent Laville
 * @since Release 9.0.0
 */
readonly class OptionsFactory implements Options
{
    public function __construct(private array $defaults)
    {
    }

    public function resolve(array $options = []): array
    {
        $resolver = new OptionsResolver();
        $this->configureOptions($resolver);
        $resolver->setDefaults($this->defaults);
        $resolver->setDeprecated(
            OptionDefinition::CACHE,
            'overtrue/phplint',
            '9.6.2',
            'The option "%name%" is deprecated and will be removed in the future, use "cache-dir" instead'
        );
        $resolver->setDeprecated(
            'format',
            'overtrue/phplint',
            '9.8.0',
            'The option "%name%" is deprecated, use "output-format" instead'
        );
        $resolver->setDeprecated(
            'output',
            'overtrue/phplint',
            '9.8.0',
            'The option "%name%" is deprecated, use "output-file" instead'
        );
        $resolver->setDeprecated(
            'extensions',
            'overtrue/phplint',
            '9.8.0',
            'The option "%name%" is deprecated, use "file-extensions" instead'
        );
        $resolver->setIgnoreUndefined();
        return $resolver->resolve($options);
    }

    protected function configureOptions(OptionsResolver $resolver): void
    {
        $definitions = [
            OptionDefinition::PATH => ['null', 'string', 'string[]'],
            OptionDefinition::EXCLUDE => ['string[]'],
            OptionDefinition::FILE_EXTENSIONS => ['string[]'],
            'extensions' => ['string[]'],
            OptionDefinition::JOBS => ['null', 'int', 'string'],
            OptionDefinition::CONFIGURATION => 'string',
            OptionDefinition::NO_CONFIGURATION => 'bool',
            OptionDefinition::CACHE_ADAPTER => [],
            OptionDefinition::CACHE => ['null', 'string'],
            OptionDefinition::CACHE_DIR => ['null', 'string'],
            OptionDefinition::CACHE_TTL => ['int', 'string'],
            OptionDefinition::NO_CACHE => 'bool',
            OptionDefinition::PROGRESS => ['null', 'string'],
            OptionDefinition::NO_PROGRESS => 'bool',
            OptionDefinition::OUTPUT_FILE => ['null', 'string'],
            'output' => ['null', 'string', ConsoleOutput::class],
            OptionDefinition::OUTPUT_FORMAT => ['string', 'string[]'],
            'format' => ['string', 'string[]'],
            OptionDefinition::WARNING => 'bool',
            OptionDefinition::OPTION_MEMORY_LIMIT => ['null', 'int', 'string'],
            OptionDefinition::IGNORE_EXIT_CODE => 'bool',
            OptionDefinition::BOOTSTRAP => ['null', 'string'],
            OptionDefinition::DRY_RUN => 'bool',
        ];

        $resolver->setDefined(array_keys($definitions));

        foreach ($definitions as $option => $allowedTypes) {
            $resolver->setAllowedTypes($option, $allowedTypes);
        }

        $resolver->setNormalizer(OptionDefinition::PATH, static fn (SymfonyOptions $options, $value) => (array) $value);

        $resolver->setNormalizer(OptionDefinition::JOBS, static fn (SymfonyOptions $options, $value) => (int) $value);

        $resolver->setNormalizer(OptionDefinition::OUTPUT_FORMAT, static fn (SymfonyOptions $options, $value) => (array) $value);

        $resolver->setNormalizer(OptionDefinition::CACHE_ADAPTER, static function (SymfonyOptions $options, $value) {
            if (true === $value) {
                return ['array'];
            }

            if (false === $value || null === $value || is_array($value) && in_array($value[0], [null, 'never'])) {
                return ['null'];
            }
            return (array) $value;
        });

        $resolver->setNormalizer(OptionDefinition::CACHE_TTL, static fn (SymfonyOptions $options, $value) => (int) $value);

        $resolver->setAllowedValues(OptionDefinition::JOBS, static fn (?string $value) => (intval($value) > 0));

        $resolver->setAllowedValues(OptionDefinition::CACHE_TTL, static fn (string $value) => (intval($value) >= 0));
    }
}
