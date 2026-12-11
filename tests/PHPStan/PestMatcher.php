<?php

declare(strict_types=1);

namespace SorgeIt\PestPluginBrowserCdp\Tests\PHPStan;

use Override;
use Pest\Expectation;
use Pest\Mixins\Expectation as Matchers;
use PhpParser\Node\Expr\MethodCall;
use PHPStan\Analyser\Scope;
use PHPStan\Reflection\MethodReflection;
use PHPStan\Reflection\ParametersAcceptorSelector;
use PHPStan\Type\DynamicMethodReturnTypeExtension;
use PHPStan\Type\Generic\GenericObjectType;
use PHPStan\Type\Type;

/**
 * For PHPStan only. A matcher returns the expectation it was called on, but its `@return self`
 * reads as Mixins\Expectation: a final class without `__get`, where PHPStan finds no `$not`.
 */
final class PestMatcher implements DynamicMethodReturnTypeExtension
{
    #[Override]
    public function getClass(): string
    {
        return Expectation::class;
    }

    #[Override]
    public function isMethodSupported(MethodReflection $methodReflection): bool
    {
        return $methodReflection->getDeclaringClass()->getName() === Matchers::class;
    }

    #[Override]
    public function getTypeFromMethodCall(MethodReflection $methodReflection, MethodCall $methodCall, Scope $scope): ?Type
    {
        $returned = ParametersAcceptorSelector::selectFromArgs($scope, $methodCall->getArgs(), $methodReflection->getVariants())->getReturnType();

        return $returned->getObjectClassNames() === [Matchers::class]
            ? new GenericObjectType(Expectation::class, [$returned->getTemplateType(Matchers::class, 'TValue')])
            : null;
    }
}
