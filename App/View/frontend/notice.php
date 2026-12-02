<?php
/**
 * Shown to people who open the WordPress host in a browser.
 *
 * Показывается тем, кто открывает хост WordPress в браузере.
 *
 * @var array $data { frontend: string }
 */
defined( 'ABSPATH' ) || exit;

header( 'Content-Type: text/html; charset=utf-8' );
$headless_name = get_bloginfo( 'name' );
?>
<!doctype html>
<html <?php language_attributes(); ?>>
<head>
	<meta charset="utf-8">
	<meta name="viewport" content="width=device-width, initial-scale=1">
	<meta name="robots" content="noindex, nofollow">
	<title><?php echo esc_html( $headless_name ); ?> — headless</title>
	<style>
		:root { color-scheme: light dark; }
		body { margin: 0; min-height: 100vh; display: grid; place-items: center; font: 16px/1.5 system-ui, sans-serif; background: Canvas; color: CanvasText; }
		main { max-width: 28rem; padding: 2rem; text-align: center; }
		h1 { font-size: 1.25rem; margin: 0 0 .5rem; }
		p { margin: 0 0 1rem; opacity: .7; }
		code { font-size: .875em; }
		a { color: inherit; }
	</style>
</head>
<body>
	<main>
		<h1><?php echo esc_html( $headless_name ); ?></h1>
		<p><?php esc_html_e( 'This WordPress runs in headless mode — there is no public frontend here.', 'dk-headless' ); ?></p>
		<?php if ( ! empty( $data['frontend'] ) ) : ?>
			<p><a href="<?php echo esc_url( $data['frontend'] ); ?>"><?php esc_html_e( 'Open the website →', 'dk-headless' ); ?></a></p>
		<?php endif; ?>
		<?php if ( current_user_can( 'edit_posts' ) ) : ?>
			<p><a href="<?php echo esc_url( admin_url() ); ?>"><?php esc_html_e( 'Go to the dashboard →', 'dk-headless' ); ?></a></p>
		<?php endif; ?>
	</main>
</body>
</html>
