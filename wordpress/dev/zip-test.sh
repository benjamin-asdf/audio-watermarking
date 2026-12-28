#!/usr/bin/env bash
## Installs the built ZIP the way WordPress does it, next to the running test shop, then deletes the
## plugin twice: once keeping the audio, once removing it (box ticked). Destroys the shop's tracks.
set -euo pipefail
cd "$(dirname "$0")"
. ./state-dir.sh
zip=$(../build-zip.sh)
docker compose stop php cli >/dev/null 2>&1
one_off() { ## user, command…: WP-CLI without the bind-mounted plugin folder
  local user=$1; shift
  docker run --rm --name earmark-wp-zip --memory 512m --user "$user" --network container:earmark-wp-web \
    -v earmark-wp-html:/var/www/html -v "$EARMARK_WP_STATE/db:/run/keys/db:ro" -v "$zip:/plugin.zip:ro" \
    -e HOME=/tmp -e WORDPRESS_DB_HOST=db -e WORDPRESS_DB_NAME=wordpress -e WORDPRESS_DB_USER=wordpress \
    -e WORDPRESS_DB_PASSWORD_FILE=/run/keys/db wordpress:cli-php8.3 "$@"
}
wp() { one_off 33:33 php -d memory_limit=512M /usr/local/bin/wp --path=/var/www/html "$@"; }
state() {
  wp eval '$f = get_option( "earmark_store_folder" ); global $wpdb;
    echo "key: ", get_option( "earmark_store_key" ) ? "there" : "gone", ", settings: ", get_option( "earmark_store_settings" ) ? "there" : "gone",
      ", masters: ", $f ? count( glob( "$f/masters/*.php" ) ) : "gone", ", previews: ", count( glob( WP_CONTENT_DIR . "/uploads/earmark-previews/*" ) ),
      ", albums: ", $wpdb->get_var( "SELECT COUNT(*) FROM $wpdb->posts WHERE post_type = \"earmark_album\"" ), ", tags: ", $wpdb->get_var( "SELECT COUNT(*) FROM $wpdb->term_taxonomy WHERE taxonomy LIKE \"earmark%\"" ),
      ", tables: ", count( $wpdb->get_col( "SHOW TABLES LIKE \"%earmark\\_%\"" ) ), "\n";' --skip-plugins
}
one_off 0:0 sh -c 'rmdir /var/www/html/wp-content/plugins/earmark-store'
wp plugin install /plugin.zip --activate | tail -n 2
echo "installed:             $(state)"
wp plugin uninstall earmark-store --deactivate --quiet
echo "deleted, audio kept:   $(state)"
wp plugin install /plugin.zip --activate --quiet
wp eval 'Earmark_Store\Settings::save( array( "delete_on_remove" => true ) );'
wp plugin uninstall earmark-store --deactivate --quiet
echo "deleted with the audio: $(state)"
echo "Run ./up.sh to start the shop again."
