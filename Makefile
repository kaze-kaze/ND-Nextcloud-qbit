.PHONY: all test lint build clean integration-start
PHP ?= php
NODE ?= node

all: test build

lint:
	@PHP_BIN="$(PHP)" NODE_BIN="$(NODE)" bash scripts/check-syntax.sh

test: lint
	@$(PHP) -d zend.assertions=1 -d assert.exception=1 tests/run_tests.php

build:
	@bash scripts/build-release.sh

clean:
	@bash scripts/build-release.sh --clean

integration-start:
	@bash tests/integration/run.sh start
