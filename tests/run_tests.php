<?php

declare(strict_types=1);

require_once __DIR__ . '/bootstrap.php';

if (ini_get('zend.assertions') !== '1') {
	fwrite(STDERR, "Assertions are disabled. Run with -d zend.assertions=1.\n");
	exit(2);
}

if (ini_get('assert.exception') !== '1') {
	ini_set('assert.exception', '1');
}
if (ini_get('assert.exception') !== '1') {
	fwrite(STDERR, "Assertion exceptions are disabled. Run with -d assert.exception=1.\n");
	exit(2);
}

$testFiles = glob(__DIR__ . '/Unit/*Test.php') ?: [];
sort($testFiles, SORT_STRING);
foreach ($testFiles as $testFile) {
	require_once $testFile;
}

$testClasses = [];
foreach (get_declared_classes() as $className) {
	if (!str_starts_with($className, 'OCA\\NdDownloaderQbit\\Tests\\Unit\\')
		|| !str_ends_with($className, 'Test')) {
		continue;
	}
	$reflection = new ReflectionClass($className);
	if ($reflection->isInstantiable()) {
		$testClasses[] = $reflection;
	}
}
usort($testClasses, static fn (ReflectionClass $a, ReflectionClass $b): int => $a->getName() <=> $b->getName());

$passed = 0;
$failed = 0;
$discovered = 0;
echo "Running ND Downloader tests...\n\n";

foreach ($testClasses as $testClass) {
	$methods = array_filter(
		$testClass->getMethods(ReflectionMethod::IS_PUBLIC),
		static fn (ReflectionMethod $method): bool => str_starts_with($method->getName(), 'test')
	);
	if ($methods === []) {
		continue;
	}
	$instance = $testClass->newInstance();
	echo 'Suite: ' . $testClass->getName() . "\n";
	foreach ($methods as $method) {
		$discovered++;
		try {
			$method->invoke($instance);
			echo '  [PASS] ' . $method->getName() . "\n";
			$passed++;
		} catch (Throwable $error) {
			$failure = $error instanceof ReflectionException && $error->getPrevious() !== null
				? $error->getPrevious()
				: ($error->getPrevious() ?? $error);
			$location = $failure->getFile() . ':' . $failure->getLine();
			echo '  [FAIL] ' . $method->getName() . ': ' . $failure->getMessage() . ' (' . $location . ")\n";
			$failed++;
		}
	}
	echo "\n";
}

if ($discovered === 0) {
	fwrite(STDERR, "No public test methods were discovered in tests/Unit/*Test.php.\n");
	exit(2);
}

echo "Summary: {$passed} passed, {$failed} failed.\n";
exit($failed === 0 ? 0 : 1);
