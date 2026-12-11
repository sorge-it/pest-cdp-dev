<?php

declare(strict_types=1);

namespace SorgeIt\PestPluginBrowserCdp\Tests\PHPStan;

use Override;
use PhpParser\Node\Expr\MethodCall;
use PHPStan\Analyser\Scope;
use PHPStan\Reflection\MethodReflection;
use PHPStan\Reflection\ParametersAcceptorSelector;
use PHPStan\Type\DynamicMethodReturnTypeExtension;
use PHPStan\Type\ObjectType;
use PHPStan\Type\Type;
use SorgeIt\PestPluginBrowserCdp\Api\AwaitableWebpage;
use SorgeIt\PestPluginBrowserCdp\Api\Webpage;

/**
 * For PHPStan only. A method of Webpage that returns the Webpage gives the AwaitableWebpage when
 * called through its `@mixin`: `AwaitableWebpage::__call()` swaps the one for the other.
 */
final readonly class WebpageChain implements DynamicMethodReturnTypeExtension
{
    /**
     * @param  class-string  $class  AwaitableWebpage or PendingAwaitablePage, which hands each call on to it
     */
    public function __construct(private string $class) {}

    #[Override]
    public function getClass(): string
    {
        return $this->class;
    }

    #[Override]
    public function isMethodSupported(MethodReflection $methodReflection): bool
    {
        return $methodReflection->getDeclaringClass()->getName() === Webpage::class;
    }

    #[Override]
    public function getTypeFromMethodCall(MethodReflection $methodReflection, MethodCall $methodCall, Scope $scope): ?Type
    {
        $returned = ParametersAcceptorSelector::selectFromArgs($scope, $methodCall->getArgs(), $methodReflection->getVariants())->getReturnType();

        return $returned->getObjectClassNames() === [Webpage::class] ? new ObjectType(AwaitableWebpage::class) : null;
    }
}
