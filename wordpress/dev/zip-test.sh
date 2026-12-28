#!/usr/bin/env bash
## Installs the built ZIP the way WordPress does it, next to the running test shop, then deletes the
## plugin twice: once keeping the audio, once removing it (box ticked). Destroys the shop's tracks.
## Needs a shop with tracks, i.e. after the browser tests. Ends with an error if anything is wrong.
set -euo pipefail
cd "$(dirname "$0")"
. ./state-dir.sh
zip=$(../build-zip.sh)
volume=$(docker compose config --format json | python3 -c 'import json, sys; print(json.load(sys.stdin)["volumes"]["earmark-wp-html"]["name"])')
docker compose stop php cli >/dev/null 2>&1
one_off() { ## user, command…: WP-CLI without the bind-mounted plugin folder
  local user=$1; shift
  docker run --rm --name earmark-wp-zip --memory 512m --user "$user" --network container:earmark-wp-web \
    -v "$volume:/var/www/html" -v "$EARMARK_WP_STATE/db:/run/keys/db:ro" -v "$zip:/plugin.zip:ro" \
    -e HOME=/tmp -e WORDPRESS_DB_HOST=db -e WORDPRESS_DB_NAME=wordpress -e WORDPRESS_DB_USER=wordpress \
    -e WORDPRESS_DB_PASSWORD_FILE=/run/keys/db wordpress:cli-php8.3 "$@"
}
wp() { one_off 33:33 php -d memory_limit=512M /usr/local/bin/wp --path=/var/www/html "$@"; }
state() { ## Counts in the folder itself, because the plugin forgets where it was.
  wp eval '$f = "'"$folder"'"; global $wpdb;
    $n = static function ( $pattern ) { return count( (array) glob( $pattern ) ); };
    echo "key: ", get_option( "earmark_store_key" ) ? "there" : "gone", ", settings: ", get_option( "earmark_store_settings" ) ? "there" : "gone",
      ", masters: ", $n( "$f/masters/*.php" ), ", buyers files: ", $n( "$f/files/*.php" ), ", previews: ", $n( WP_CONTENT_DIR . "/uploads/earmark-previews/*" ),
      ", albums: ", $wpdb->get_var( "SELECT COUNT(*) FROM $wpdb->posts WHERE post_type = \"earmark_album\"" ), ", tags: ", $wpdb->get_var( "SELECT COUNT(*) FROM $wpdb->term_taxonomy WHERE taxonomy LIKE \"earmark%\"" ),
      ", tables: ", count( $wpdb->get_col( "SHOW TABLES LIKE \"%earmark\\_%\"" ) );' --skip-plugins
}
failed=0
expect() { ## what, state, pattern (extended regular expression for the whole line)
  if [[ $2 =~ ^$3$ ]]; then echo "  ok   $1: $2"; else echo "  FAIL $1: $2"; echo "       expected: $3"; failed=1; fi
}

folder=$(wp option get earmark_store_folder)
one_off 0:0 sh -c 'rmdir /var/www/html/wp-content/plugins/earmark-store'
wp plugin install /plugin.zip --activate | tail -n 2
before=$(state)
some='[1-9][0-9]*'
expect "installed" "$before" "key: there, settings: there, masters: $some, buyers files: $some, previews: $some, albums: $some, tags: $some, tables: 4"
wp plugin uninstall earmark-store --deactivate --quiet
expect "deleted, audio kept" "$(state)" "${before/key: there, settings: there/key: gone, settings: gone}"
wp plugin install /plugin.zip --activate --quiet
wp eval 'Earmark_Store\Settings::save( array( "delete_on_remove" => true ) );'
wp plugin uninstall earmark-store --deactivate --quiet
expect "deleted with the audio" "$(state)" "key: gone, settings: gone, masters: 0, buyers files: 0, previews: 0, albums: 0, tags: 0, tables: 0"
echo "Run ./down.sh and ./up.sh to start the shop again (nginx has lost the plugin folder)."
exit "$failed"
