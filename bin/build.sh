#!/bin/sh
# Genera dist/payway-woocommerce.zip con el último commit, listo para instalar en WordPress.
set -e
cd "$(dirname "$0")/.."
mkdir -p dist
git archive --format=zip --prefix=payway-woocommerce/ -o dist/payway-woocommerce.zip HEAD
echo "dist/payway-woocommerce.zip"
