# ESLint, which checks the JavaScript that the package sends to the browser. Only CI runs it, so the
# package itself needs no Node. Dependabot updates the digest and the packages; `npm ci` installs
# each package of the lock with its integrity hash.
FROM node:24-alpine@sha256:c20202e30389495313c0525dea9595a486ff2b09dda6bdf40bf95706e2498a54

WORKDIR /opt/eslint
COPY package.json package-lock.json ./
RUN npm ci --no-audit --no-fund
COPY eslint.config.mjs .
ENTRYPOINT ["/opt/eslint/node_modules/.bin/eslint", "--config", "/opt/eslint/eslint.config.mjs"]
