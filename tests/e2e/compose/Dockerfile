# PHP-FPM for the relying party and the apps the runs build, with Composer,
# and Node for Playwright's packages and the Breeze app's assets.
# Docker's official images through Google's Docker Hub mirror: Docker Hub
# limits anonymous pulls per IP, which shared CI runners exhaust.
FROM mirror.gcr.io/library/node:24.22.3-trixie-slim AS node

FROM mirror.gcr.io/library/php:8.5.13-fpm-trixie

RUN apt-get update \
    && apt-get install --yes --no-install-recommends unzip \
    && rm -rf /var/lib/apt/lists/*

COPY --from=mirror.gcr.io/library/composer:2.11.2 /usr/bin/composer /usr/local/bin/composer
COPY --from=node /usr/local/bin/node /usr/local/bin/node
COPY --from=node /usr/local/lib/node_modules/npm /usr/local/lib/node_modules/npm
RUN ln -s ../lib/node_modules/npm/bin/npm-cli.js /usr/local/bin/npm \
    && ln -s ../lib/node_modules/npm/bin/npx-cli.js /usr/local/bin/npx

# Owned by www-data, so the volumes mounted here start out writable for it
# (/src/lanyard-breeze: the Breeze app bin/ci/conformance laravel and
# bin/ci/release-e2e build; /src/my-idp, /src/example-kit and
# /src/example-breeze: the starter kit and the example app bin/ci/release-e2e
# installs).
RUN mkdir -p /src/lanyard /src/lanyard-breeze /src/my-idp /src/example-kit /src/example-breeze /ca \
    && chown www-data:www-data /src/lanyard /src/lanyard-breeze /src/my-idp /src/example-kit /src/example-breeze /ca

# www-data's own home (/var/www) isn't writable, and Composer, npm and
# PsySH (tinker) keep their caches and settings under HOME. Path repositories
# (this repo's packages/) are copied into vendor/, not linked: a link into
# this repo's volume would dangle in a container that doesn't mount it (the
# Breeze app's).
ENV HOME=/tmp COMPOSER_MIRROR_PATH_REPOS=1
