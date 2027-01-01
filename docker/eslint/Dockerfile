# ESLint, which checks the JavaScript that the package sends to the browser. Only CI runs it, so the
# package itself needs no Node. Dependabot updates the digest and the packages; `npm ci` installs
# each package of the lock with its integrity hash.
FROM node:24-alpine@sha256:deb5d6677935319519001805859a80efb24b45a7e9e291f574809f3b938eba6f

WORKDIR /opt/eslint
COPY package.json package-lock.json ./
RUN npm ci --no-audit --no-fund
COPY eslint.config.mjs .
ENTRYPOINT ["/opt/eslint/node_modules/.bin/eslint", "--config", "/opt/eslint/eslint.config.mjs"]
