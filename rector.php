<?php

declare(strict_types=1);

use Rector\CodeQuality\Rector\CallLike\AddNameToBooleanArgumentRector;
use Rector\CodeQuality\Rector\CallLike\AddNameToNullArgumentRector;
use Rector\Config\RectorConfig;
use Rector\Set\ValueObject\SetList;

// The PHPUnit sets by path: PHPUnitSetList sits in Rector's own vendor folder, which editors do not index, and
// its constants are these paths.
$phpunitSets = __DIR__ . '/vendor/rector/rector/vendor/rector/rector-phpunit/config/sets/';

// Every set that applies to this code. The naming, early-return and instanceof sets are gone from Rector 2.9,
// and the Carbon, Doctrine, Symfony and Behat sets need packages this library does not use.
return RectorConfig::configure()
    ->withBootstrapFiles([__DIR__ . '/vendor/autoload.php'])
    ->withPaths([__DIR__ . '/src', __DIR__ . '/tests'])
    // PHP 8.4, the lowest version composer.json allows; withPhpSets() reads it from there.
    ->withPhpVersion(phpVersion: 80_400)
    ->withPhpSets()
    ->withSets([
        SetList::CODE_QUALITY,
        SetList::CODING_STYLE,
        SetList::DEAD_CODE,
        SetList::PRIVATIZATION,
        SetList::RECTOR_PRESET,
        SetList::TYPE_DECLARATION,
        SetList::TYPE_DECLARATION_DOCBLOCKS,
        $phpunitSets . 'phpunit-code-quality.php',
        $phpunitSets . 'phpunit-mock-to-stub.php',
        $phpunitSets . 'phpunit-narrow-asserts.php',
    ])
    ->withComposerBased(phpunit: true)
    ->withAttributesSets(phpunit: true)
    // The rules of SetList::NAMED_ARGS that no set above already loads, without
    // ExplicitAttributeNamedArgsRector: it names the arguments of PHPUnit attributes such as #[CoversClass],
    // which PHPUnit marks @no-named-arguments, so PHPStan and Mago reject its result.
    ->withRules([
        AddNameToBooleanArgumentRector::class,
        AddNameToNullArgumentRector::class,
    ])
    ->withImportNames(importShortClasses: false)
    ->withTreatClassesAsFinal();
