#!/bin/bash

set -e

MAILBOOK_REPO="https://github.com/Xammie/mailbook.git"
MAILBOOK_COMMIT="213f8310c91982e95c020c732e43d8e6ff2c6ac0"

echo "Cloning Mailbook project from Git"
git init --quiet ../mailbook
cd ../mailbook
git remote add origin "${MAILBOOK_REPO}"
git fetch --quiet --depth 1 origin "${MAILBOOK_COMMIT}"
git checkout --quiet FETCH_HEAD

# Mailbook declares some component props with types its own tags do not satisfy.
# Fails once the pinned commit has the fixes, so that the patch gets removed.
git apply ../bladestan/tests/mailbook-signatures.patch

composer install --quiet --prefer-dist
composer show --direct

echo "Add Bladestan from source"
composer config minimum-stability dev
composer config repositories.0 '{ "type": "path", "url": "../bladestan", "options": { "symlink": false } }'

# No version information with "type":"path"
composer require --dev --optimize-autoloader "tomasvotruba/bladestan:*"

echo "Test Mailbook project"
# The view directory is analysed like any other path: PHPStan discovers the
# .blade.php files and Bladestan hands it their compiled form.
vendor/bin/phpstan analyse src config resources/views
