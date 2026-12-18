# Records the demo of the README and the social preview in Docker: no local PHP, Node or VHS
# needed. `make -C demo all` from the root of the package.

.DEFAULT_GOAL := help

ROOT  := $(abspath $(CURDIR)/..)
IMAGE := pest-plugin-browser-cdp-demo
# As the user of the host: files the container writes stay the user's on Linux too. Both browsers
# go to app/.cache, so that `install` downloads them once. 4 CPUs, as many as a GitHub-hosted Linux
# runner has for a public repository. RUNS, from the environment or the command line, goes to
# measure.php.
RUN   := docker run --rm --init --cpus 4 --memory 4g --user $(shell id -u):$(shell id -g) -e HOME=/tmp -e RUNS \
	-e CDP_BROWSER_PATH=/app/demo/app/.cache/cdp-browser -e PLAYWRIGHT_BROWSERS_PATH=/app/demo/app/.cache/ms-playwright \
	-v "$(ROOT):/app" -w /app/demo/app $(IMAGE)

.PHONY: help build install preflight measure check gif png all clean

help: ## Show the targets
	@grep -E '^[a-z]+:.*## ' $(MAKEFILE_LIST) | awk 'BEGIN {FS = ":.*## "}; {printf "  %-10s %s\n", $$1, $$2}'

build: ## Build the image: VHS with PHP 8.4, Node and Composer
	docker build -q -t $(IMAGE) $(CURDIR)

# Pest finds a test only below the project, so each stack gets a copy of app/tests. So that both
# stacks run the same Chrome, app/cdp/.chrome-version pins the Chrome for Testing that the
# Playwright of app/original/package.json installs.
install: build ## Install both stacks and their browsers: pest-plugin-browser with Playwright, and this package from this checkout
	$(RUN) sh -c 'cd original && rm -rf vendor composer.lock node_modules package-lock.json tests && cp -R ../tests . \
		&& composer install --no-interaction --no-progress -q \
		&& npm install --no-audit --no-fund --loglevel=error && npx playwright install --only-shell chromium'
	$(RUN) sh -c 'cd cdp && rm -rf vendor composer.lock tests && cp -R ../tests . \
		&& composer install --no-interaction --no-progress -q && vendor/bin/cdp-browser install'

preflight: install ## Check that both stacks pass the tests before a measurement or a recording
	$(RUN) php run.php original --processes=4
	$(RUN) php run.php cdp --processes=4

# Without VHS in the container, so the recording does not share the CPUs with the runs.
measure: preflight ## Write output/measure.txt: the versions, RUNS runs (5 by default) of each stack in 1 and in 4 processes, and the Node server after Pest
	mkdir -p output
	$(RUN) php measure.php > output/measure.txt
	cat output/measure.txt

check: build ## Fail when the median wall time or CPU time of this package in output/measure.txt is not below that of the original, in 1 or in 4 processes
	$(RUN) php check.php

# The last beat of the GIF, like the preview, shows the medians in output/measure.txt: after a
# change to the package, run `measure` first.
gif: preflight ## Record output/demo.gif
	mkdir -p output
	$(RUN) vhs ../demo.tape

# GitHub does not read the preview from the repository: upload it under Settings → Social preview.
png: build ## Record output/social.png
	mkdir -p output
	# The preview fails here with its reason, not at the wait of VHS.
	$(RUN) php social.php > /dev/null
	$(RUN) vhs ../social.tape

all: measure gif png ## Measure, then record both

clean: ## Remove the installed stacks and their browsers
	rm -rf app/.cache app/original/vendor app/original/composer.lock app/original/node_modules app/original/package-lock.json \
		app/original/tests app/cdp/vendor app/cdp/composer.lock app/cdp/tests
