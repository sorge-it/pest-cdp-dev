# Runs the browser tests of open source projects in Docker, with pest-plugin-browser and with this
# checkout. `make -C works-with relaticle` from the root of the package; ARGS goes to Pest.

.DEFAULT_GOAL := help

ROOT     := $(abspath $(CURDIR)/..)
PROJECTS := relaticle trypost coolify
IMAGE     = pest-plugin-browser-cdp-works-with-$*
export PROCESSES ?= 4
export LIMIT ?= 3600
# Shared memory for Chrome, and 4 CPUs, as many as a GitHub-hosted Linux runner has.
RUN       = docker run --rm --init --cpus 4 --memory 8g --shm-size 1g -e PROCESSES -e LIMIT -v "$(CURDIR)/output/$*:/output"

.PHONY: help clean $(PROJECTS) $(PROJECTS:%=build-%) $(PROJECTS:%=run-%) $(PROJECTS:%=compare-%)

help: ## Show the targets
	@echo "  $(PROJECTS): build, run with both packages, compare"
	@grep -hE '^[a-z%$$()A-Z:=-]+: .*## ' $(MAKEFILE_LIST) | sed -E 's/^\$$\(PROJECTS:%=([a-z]+-%)\).*## /  \1  /; s/: .*## /  /'

$(PROJECTS): %: build-% run-% compare-%

$(PROJECTS:%=build-%): build-%: ## Build both images of the project
	docker build -q --build-arg PROJECT=$* --build-context package=$(ROOT) --target original -t $(IMAGE):original $(CURDIR)
	docker build -q --build-arg PROJECT=$* --build-context package=$(ROOT) --target cdp -t $(IMAGE):cdp $(CURDIR)

# One run after the other: they do not share the CPUs.
$(PROJECTS:%=run-%): run-%: ## Run the tests with both packages; logs, reports and measurements go to output/
	install -d -m 777 output/$*
	rm -f output/$*/*
	$(RUN) $(IMAGE):original $(ARGS)
	$(RUN) $(IMAGE):cdp $(ARGS)

$(PROJECTS:%=compare-%): compare-%: ## Name each test that fails with only one package
	$(RUN) -v "$(CURDIR)/compare.php:/compare.php:ro" --entrypoint php $(IMAGE):cdp /compare.php /output

clean: ## Remove the images and output/
	-docker rmi $(PROJECTS:%=pest-plugin-browser-cdp-works-with-%:original) $(PROJECTS:%=pest-plugin-browser-cdp-works-with-%:cdp)
	rm -rf output
