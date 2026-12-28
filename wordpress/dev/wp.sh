#!/usr/bin/env bash
## Runs WP-CLI in the test shop: ./wp.sh plugin list
exec docker exec -i earmark-wp-cli php -d memory_limit=512M /usr/local/bin/wp --path=/var/www/html "$@"
