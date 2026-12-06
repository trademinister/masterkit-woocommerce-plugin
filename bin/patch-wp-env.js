/**
 * wp-env запускает WP-CLI в контейнере под UID хоста. Если хост — root, WP-CLI
 * отказывается работать без WP_CLI_ALLOW_ROOT (wp-cli.yml для этого не читается).
 * Патч добавляет переменную в окружение контейнеров wordpress, cli и их тестовых копий.
 * Apache под root тоже не стартует: при UID хоста 0 он работает как www-data (33),
 * а bin/stand.sh открывает каталоги WordPress стенда на запись.
 * Запускается из npm postinstall; повторный запуск ничего не меняет.
 */
const fs = require( 'fs' );
const path = require( 'path' );

const file = path.join( __dirname, '..', 'node_modules', '@wordpress', 'env', 'lib', 'runtime', 'docker', 'build-docker-compose-config.js' );
if ( ! fs.existsSync( file ) ) {
	process.exit( 0 );
}
const anchor = "WP_TESTS_DIR: '/wordpress-phpunit',";
let src = fs.readFileSync( file, 'utf8' );
if ( src.includes( 'WP_CLI_ALLOW_ROOT' ) && src.includes( 'masterkasa-apache-user' ) ) {
	process.exit( 0 );
}
const count = src.split( anchor ).length - 1;
if ( count !== 4 && ! src.includes( 'WP_CLI_ALLOW_ROOT' ) ) {
	console.error( `patch-wp-env: expected 4 anchors, found ${ count }; wp-env changed, update bin/patch-wp-env.js` );
	process.exit( 1 );
}
if ( ! src.includes( 'WP_CLI_ALLOW_ROOT' ) ) {
	src = src.split( anchor ).join( anchor + "\n\t\t\t\tWP_CLI_ALLOW_ROOT: '1'," );
}
// masterkasa-apache-user
src = src.split( "APACHE_RUN_USER: '#' + hostUser.uid" ).join( "APACHE_RUN_USER: '#' + ( hostUser.uid === '0' ? '33' : hostUser.uid ) /* masterkasa-apache-user */" );
src = src.split( "APACHE_RUN_GROUP: '#' + hostUser.gid" ).join( "APACHE_RUN_GROUP: '#' + ( hostUser.gid === '0' ? '33' : hostUser.gid )" );
fs.writeFileSync( file, src );
console.log( 'patch-wp-env: applied' );
