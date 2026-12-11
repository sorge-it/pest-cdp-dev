<?php

declare(strict_types=1);

namespace SorgeIt\PestPluginBrowserCdp\Tests\PHPStan;

use Override;
use Pest\PendingCalls\UsesCall;
use PhpParser\Node\Expr\FuncCall;
use PhpParser\Node\Expr\MethodCall;
use PHPStan\Analyser\Scope;
use PHPStan\Reflection\FunctionReflection;
use PHPStan\Reflection\MethodReflection;
use PHPStan\Reflection\ParameterReflection;
use PHPStan\Type\FunctionParameterClosureThisExtension;
use PHPStan\Type\MethodParameterClosureThisExtension;
use PHPStan\Type\ObjectType;
use PHPStan\Type\Type;
use PHPUnit\Framework\TestCase as BaseTestCase;
use SorgeIt\PestPluginBrowserCdp\Tests\App\TestCase as AppTestCase;
use SorgeIt\PestPluginBrowserCdp\Tests\Example\TestCase as ExampleTestCase;
use SorgeIt\PestPluginBrowserCdp\Tests\TestCase;

/**
 * For PHPStan only. Pest types `$this` in a closure of `it()` as TestCall. Pest.php extends `App`
 * from App\TestCase, the rest from TestCase; the fixtures of WorkersTest and a hook of Pest.php get
 * PHPUnit's test case, which holds for each.
 */
final class PestClosureThis implements FunctionParameterClosureThisExtension, MethodParameterClosureThisExtension
{
    #[Override]
    public function isFunctionSupported(FunctionReflection $functionReflection, ParameterReflection $parameter): bool
    {
        return in_array($functionReflection->getName(), ['it', 'test', 'beforeEach', 'afterEach'], true) && $parameter->getName() === 'closure';
    }

    #[Override]
    public function getClosureThisTypeFromFunctionCall(FunctionReflection $functionReflection, FuncCall $functionCall, ParameterReflection $parameter, Scope $scope): Type
    {
        $file = $scope->getFile();

        return new ObjectType(match (true) {
            str_contains($file, DIRECTORY_SEPARATOR.'tests'.DIRECTORY_SEPARATOR.'App'.DIRECTORY_SEPARATOR) => AppTestCase::class,
            str_contains($file, DIRECTORY_SEPARATOR.'tests'.DIRECTORY_SEPARATOR.'Example'.DIRECTORY_SEPARATOR.'Laravel'.DIRECTORY_SEPARATOR) => ExampleTestCase::class,
            // The fixtures of WorkersTest run in a suite of their own, without the extend of Pest.php.
            str_contains($file, DIRECTORY_SEPARATOR.'tests'.DIRECTORY_SEPARATOR.'Fixtures'.DIRECTORY_SEPARATOR) => BaseTestCase::class,
            default => TestCase::class,
        });
    }

    #[Override]
    public function isMethodSupported(MethodReflection $methodReflection, ParameterReflection $parameter): bool
    {
        return $methodReflection->getDeclaringClass()->getName() === UsesCall::class && in_array($methodReflection->getName(), ['beforeEach', 'afterEach'], true);
    }

    #[Override]
    public function getClosureThisTypeFromMethodCall(MethodReflection $methodReflection, MethodCall $methodCall, ParameterReflection $parameter, Scope $scope): Type
    {
        return new ObjectType(BaseTestCase::class);
    }
}
