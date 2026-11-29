<?php

declare(strict_types=1);

use Rector\CodeQuality\Rector\Attribute\SortAttributeNamedArgsRector;
use Rector\CodeQuality\Rector\CallLike\AddNameToBooleanArgumentRector;
use Rector\CodeQuality\Rector\CallLike\AddNameToNullArgumentRector;
use Rector\CodeQuality\Rector\FuncCall\SortCallLikeNamedArgsRector;
use Rector\Config\RectorConfig;
use Rector\DeadCode\Rector\MethodCall\RemoveNullNamedArgOnNullDefaultParamRector;
use Rector\PHPUnit\Set\PHPUnitSetList;
use Rector\Set\ValueObject\SetList;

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
        PHPUnitSetList::PHPUNIT_CODE_QUALITY,
        PHPUnitSetList::PHPUNIT_MOCK_TO_STUB,
        PHPUnitSetList::PHPUNIT_NARROW_ASSERTS,
    ])
    ->withComposerBased(phpunit: true)
    ->withAttributesSets(phpunit: true)
    // The rules of SetList::NAMED_ARGS, without ExplicitAttributeNamedArgsRector: it names the arguments of
    // PHPUnit attributes such as #[CoversClass], which PHPUnit marks @no-named-arguments, so PHPStan and
    // Mago reject its result.
    ->withRules([
        AddNameToBooleanArgumentRector::class,
        AddNameToNullArgumentRector::class,
        RemoveNullNamedArgOnNullDefaultParamRector::class,
        SortAttributeNamedArgsRector::class,
        SortCallLikeNamedArgsRector::class,
    ])
    ->withImportNames(importShortClasses: false);
