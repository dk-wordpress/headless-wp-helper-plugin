// Settings → Headless. Native WordPress UI: @wordpress/components + the option saved via /wp/v2/settings.
// Настройки → Headless. Родной UI WordPress: @wordpress/components + опция сохраняется через /wp/v2/settings.
//
// @wordpress/* imports are NOT bundled: @wordpress/scripts maps them to the globals wp.element,
// wp.components, wp.apiFetch… that WordPress already loads (see build/index.asset.php).
// Импорты @wordpress/* НЕ попадают в бандл: @wordpress/scripts заменяет их глобальными wp.element,
// wp.components, wp.apiFetch…, которые WordPress уже загружает (см. build/index.asset.php).
import './index.scss';

import domReady from '@wordpress/dom-ready';
import apiFetch from '@wordpress/api-fetch';
import { createRoot, useEffect, useState } from '@wordpress/element';
import { __, sprintf } from '@wordpress/i18n';
import { useDispatch, useSelect } from '@wordpress/data';
import { store as noticesStore } from '@wordpress/notices';
import {
	Button,
	ExternalLink,
	Flex,
	Notice,
	NoticeList,
	Panel,
	PanelBody,
	PanelRow,
	SelectControl,
	Spinner,
	TextControl,
	TextareaControl,
	ToggleControl,
	__experimentalHeading as Heading,
	__experimentalText as Text,
} from '@wordpress/components';

const OPTION = 'headless_settings';
const page = window.headlessSettings || {};

/** API modules: id → label and description. */
/** API-модули: id → название и описание. */
const API_MODULES = [
	{
		id: 'menus',
		label: __( 'Menus', 'dk-headless' ),
		help: __( 'GET /headless/v1/menus/{location} — menu items by theme location (core requires an admin).', 'dk-headless' ),
	},
	{
		id: 'reading',
		label: __( 'Reading settings', 'dk-headless' ),
		help: __( 'GET /headless/v1/settings/reading — front page, posts page, posts per page, search engine visibility.', 'dk-headless' ),
	},
	{
		id: 'acfOptions',
		label: __( 'ACF options', 'dk-headless' ),
		help: __( 'GET /headless/v1/options — whitelisted fields of ACF options pages (filter headless_options_fields).', 'dk-headless' ),
	},
	{
		id: 'comments',
		label: __( 'Comments', 'dk-headless' ),
		help: __( 'Threads and submission honoring Settings → Discussion; product reviews with ratings. REST + GraphQL.', 'dk-headless' ),
	},
	{
		id: 'checkout',
		label: __( 'WooCommerce checkout', 'dk-headless' ),
		help: __( 'GET /headless/v1/checkout-settings — countries, states, field rules, payment methods, terms.', 'dk-headless' ),
	},
	{
		id: 'account',
		label: __( 'WooCommerce My Account', 'dk-headless' ),
		help: __( 'Customer login, registration, password reset, orders, addresses and downloads.', 'dk-headless' ),
	},
	{
		id: 'gravityForms',
		label: __( 'Gravity Forms', 'dk-headless' ),
		help: __( 'Form schema and submission through GFAPI: validation, conditional logic, multi-page forms, notifications.', 'dk-headless' ),
	},
	{
		id: 'acfFlexible',
		label: __( 'ACF Flexible Content', 'dk-headless' ),
		help: __( 'Flexible content fields of posts and pages as sections (headless_sections / headlessSections) — the frontend renders each layout with its own component.', 'dk-headless' ),
	},
	{
		id: 'redirects',
		label: __( 'Redirection', 'dk-headless' ),
		help: __( 'Rules of the Redirection plugin (URL match, redirects and 404/410) — applied by the frontend before rendering.', 'dk-headless' ),
	},
	{
		id: 'search',
		label: __( 'Search (Relevanssi)', 'dk-headless' ),
		help: __( 'Site search for the frontend; uses Relevanssi when installed (it is switched off for core REST searches).', 'dk-headless' ),
	},
];

/** A random secret, like wp_generate_password( 40, false ). */
/** Случайный секрет, как wp_generate_password( 40, false ). */
const generateSecret = () => {
	const chars = 'ABCDEFGHIJKLMNOPQRSTUVWXYZabcdefghijklmnopqrstuvwxyz0123456789';
	const bytes = window.crypto.getRandomValues( new Uint8Array( 40 ) );
	return Array.from( bytes, ( b ) => chars[ b % chars.length ] ).join( '' );
};

/**
 * Load and save the option. One object in state — the whole option, as stored.
 *
 * Загрузка и сохранение опции. В state один объект — вся опция, как она хранится.
 * Custom hook (use…): reusable state logic. State is immutable — always a new object via { ...s },
 * otherwise React won't notice the change and won't re-render.
 * Кастомный хук (use…): переиспользуемая логика состояния. State неизменяем — всегда новый объект
 * через { ...s }, иначе React не заметит изменения и не перерисует компонент.
 */
const useSettings = () => {
	const [ settings, setSettings ] = useState( null );
	const [ isSaving, setIsSaving ] = useState( false );
	const { createSuccessNotice, createErrorNotice, removeAllNotices } = useDispatch( noticesStore );

	// Runs once after the first render (empty deps []). apiFetch adds the X-WP-Nonce header itself
	// (wp-admin preloads it), so the cookie session works for REST — no manual nonce handling.
	// Выполняется один раз после первого рендера (пустые зависимости []). apiFetch сам добавляет
	// заголовок X-WP-Nonce (wp-admin его подгружает), поэтому cookie-сессия работает в REST — nonce вручную не нужен.
	useEffect( () => {
		apiFetch( { path: '/wp/v2/settings' } ).then( ( all ) => setSettings( all[ OPTION ] ) );
	}, [] );

	const update = ( key, value ) => setSettings( ( s ) => ( { ...s, [ key ]: value } ) );
	const setModule = ( id, on ) => setSettings( ( s ) => ( { ...s, modules: { ...s.modules, [ id ]: on } } ) );

	const save = () => {
		setIsSaving( true );
		removeAllNotices();
		apiFetch( { path: '/wp/v2/settings', method: 'POST', data: { [ OPTION ]: settings } } )
			.then( ( all ) => {
				setSettings( all[ OPTION ] );
				createSuccessNotice( __( 'Settings saved. Modules switched on or off take effect on the next request.', 'dk-headless' ) );
			} )
			.catch( ( error ) => createErrorNotice( error.message ) )
			.finally( () => setIsSaving( false ) );
	};

	return { settings, update, setModule, save, isSaving };
};

const Notices = () => {
	const { removeNotice } = useDispatch( noticesStore );
	const notices = useSelect( ( select ) => select( noticesStore ).getNotices() );
	return notices.length ? <NoticeList notices={ notices } onRemove={ removeNotice } /> : null;
};

/** Module toggle with "Requires WooCommerce" when the plugin it needs is inactive. */
/** Переключатель модуля с пометкой "Requires WooCommerce", если нужный плагин не активен. */
const ModuleToggle = ( { id, label, help, settings, setModule } ) => {
	const info = page.modules?.[ id ] || { available: true, requires: [] };
	const missing = ! info.available && info.requires.length > 0;
	return (
		<PanelRow className="headless-module">
			<ToggleControl
				label={ label }
				help={
					missing ? (
						<>
							{ help }{ ' ' }
							<strong className="headless-module__missing">
								{ sprintf( __( 'Requires %s — not active.', 'dk-headless' ), info.requires.join( ', ' ) ) }
							</strong>
						</>
					) : (
						help
					)
				}
				checked={ !! settings.modules[ id ] }
				onChange={ ( on ) => setModule( id, on ) }
				__nextHasNoMarginBottom
			/>
		</PanelRow>
	);
};

/** "Test the connection" / "Clear the frontend cache" + the last webhook result. */
/** «Проверить соединение» / «Очистить кэш фронтенда» + результат последнего вебхука. */
const RevalidateTools = ( { enabled } ) => {
	const [ last, setLast ] = useState( page.lastRevalidate );
	const [ busy, setBusy ] = useState( '' );

	const run = ( kind, tags ) => {
		setBusy( kind );
		apiFetch( { path: '/headless/v1/revalidate', method: 'POST', data: { tags } } )
			.then( setLast )
			.catch( ( error ) => setLast( { ok: false, message: error.message, time: Date.now() / 1000, tags } ) )
			.finally( () => setBusy( '' ) );
	};

	return (
		<>
			<PanelRow>
				<Flex justify="flex-start" gap={ 2 } wrap>
					<Button variant="secondary" disabled={ ! enabled || !! busy } onClick={ () => run( 'test', [] ) } __next40pxDefaultSize>
						{ busy === 'test' ? <Spinner /> : null }
						{ __( 'Test the connection', 'dk-headless' ) }
					</Button>
					<Button variant="secondary" disabled={ ! enabled || !! busy } onClick={ () => run( 'all', [ 'wp', 'woo' ] ) } __next40pxDefaultSize>
						{ busy === 'all' ? <Spinner /> : null }
						{ __( 'Clear the whole frontend cache', 'dk-headless' ) }
					</Button>
				</Flex>
			</PanelRow>
			{ ! enabled && <Text variant="muted">{ __( 'Switch the module on and save the settings first.', 'dk-headless' ) }</Text> }
			{ last && (
				<Notice status={ last.ok ? 'success' : 'error' } isDismissible={ false } className="headless-last">
					<strong>{ last.ok ? __( 'Last webhook: OK', 'dk-headless' ) : __( 'Last webhook failed', 'dk-headless' ) }</strong>
					{ ' — ' }
					{ new Date( last.time * 1000 ).toLocaleString() }
					{ last.status ? ` · HTTP ${ last.status }` : '' }
					<br />
					{ last.tags?.length ? `tags: ${ last.tags.join( ', ' ) }` : __( 'no tags (connection test)', 'dk-headless' ) }
					{ last.reason ? ` · ${ last.reason }` : '' }
					{ last.message ? <><br />{ last.message }</> : null }
				</Notice>
			) }
		</>
	);
};

const SettingsPage = () => {
	const { settings, update, setModule, save, isSaving } = useSettings();

	if ( ! settings ) {
		return <Spinner />;
	}

	const frontendLocked = page.constants?.frontendUrl;
	const secretLocked = page.constants?.revalidateSecret;

	return (
		<>
			<Heading level={ 1 }>{ __( 'Headless', 'dk-headless' ) }</Heading>
			<Text as="p" className="headless-intro">
				{ __( 'WordPress as a headless CMS for a Next.js frontend. Switch on only what your frontend uses.', 'dk-headless' ) }
			</Text>
			<Notices />

			<Panel>
				<PanelBody title={ __( 'Frontend', 'dk-headless' ) }>
					<PanelRow>
						<TextControl
							label={ __( 'Frontend URL', 'dk-headless' ) }
							help={
								frontendLocked
									? __( 'Set by HEADLESS_FRONTEND_URL in wp-config.php.', 'dk-headless' )
									: __( 'Where the Next.js site lives, e.g. https://example.com. Used for redirects, "Visit site" and the revalidation webhook.', 'dk-headless' )
							}
							type="url"
							value={ settings.frontendUrl }
							disabled={ frontendLocked }
							onChange={ ( v ) => update( 'frontendUrl', v ) }
							__next40pxDefaultSize
							__nextHasNoMarginBottom
						/>
					</PanelRow>
					<PanelRow>
						<TextControl
							label={ __( 'Frontend API user (login)', 'dk-headless' ) }
							help={
								page.constants?.apiUser
									? __( 'Set by HEADLESS_API_USER in wp-config.php.', 'dk-headless' )
									: __( 'The WordPress user the Next.js server authenticates as (Application Password). Only this user may call the private headless endpoints. Empty = any Application Password user except customers.', 'dk-headless' )
							}
							value={ settings.apiUser }
							disabled={ !! page.constants?.apiUser }
							onChange={ ( v ) => update( 'apiUser', v ) }
							__next40pxDefaultSize
							__nextHasNoMarginBottom
						/>
					</PanelRow>
					<ModuleToggle
						id="frontend"
						label={ __( 'Disable the WordPress frontend', 'dk-headless' ) }
						help={ __( 'Whatever theme is active, every frontend page shows a short "headless mode" notice (404 + noindex). wp-admin, REST, GraphQL and Yoast sitemaps keep working.', 'dk-headless' ) }
						settings={ settings }
						setModule={ setModule }
					/>
					{ settings.modules.frontend && (
						<>
							<PanelRow>
								<ToggleControl
									label={ __( 'Redirect visitors to the frontend', 'dk-headless' ) }
									help={ __( 'Optional: instead of the notice, send visitors to the same path on the frontend URL.', 'dk-headless' ) }
									checked={ settings.redirectToFrontend }
									onChange={ ( v ) => update( 'redirectToFrontend', v ) }
									__nextHasNoMarginBottom
								/>
							</PanelRow>
							{ settings.redirectToFrontend && (
								<PanelRow>
									<SelectControl
										label={ __( 'Redirect status', 'dk-headless' ) }
										value={ settings.redirectStatus }
										options={ [
											{ value: 302, label: __( '302 — temporary (while testing)', 'dk-headless' ) },
											{ value: 301, label: __( '301 — permanent', 'dk-headless' ) },
											{ value: 307, label: '307' },
											{ value: 308, label: '308' },
										] }
										onChange={ ( v ) => update( 'redirectStatus', Number( v ) ) }
										__next40pxDefaultSize
										__nextHasNoMarginBottom
									/>
								</PanelRow>
							) }
							<PanelRow>
								<ToggleControl
									label={ __( 'Register menu locations', 'dk-headless' ) }
									help={ __( 'header_menu, header_menu_mobile, footer_menu — for any theme. Turn off if the theme already has the locations you use.', 'dk-headless' ) }
									checked={ settings.registerMenus }
									onChange={ ( v ) => update( 'registerMenus', v ) }
									__nextHasNoMarginBottom
								/>
							</PanelRow>
						</>
					) }
				</PanelBody>

				<PanelBody title={ __( 'Security', 'dk-headless' ) }>
					<ModuleToggle
						id="restAuth"
						label={ __( 'REST API: login required', 'dk-headless' ) }
						help={ __( 'Guests get 401 on /wp-json. The frontend server signs in with an Application Password.', 'dk-headless' ) }
						settings={ settings }
						setModule={ setModule }
					/>
					{ settings.modules.restAuth && (
						<PanelRow>
							<TextareaControl
								label={ __( 'Public route prefixes', 'dk-headless' ) }
								help={ __( 'One per line. /wc/store — WooCommerce Store API: the cart in the browser needs it.', 'dk-headless' ) }
								value={ settings.restPublicPrefixes.join( '\n' ) }
								onChange={ ( v ) => update( 'restPublicPrefixes', v.split( '\n' ) ) }
								rows={ 3 }
								__nextHasNoMarginBottom
							/>
						</PanelRow>
					) }
				</PanelBody>

				<PanelBody title={ __( 'API for the frontend', 'dk-headless' ) }>
					<Text variant="muted" as="p">
						{ __( 'Routes under /wp-json/headless/v1. All of them need the frontend’s Application Password.', 'dk-headless' ) }
					</Text>
					{ API_MODULES.map( ( m ) => (
						<ModuleToggle key={ m.id } { ...m } settings={ settings } setModule={ setModule } />
					) ) }
				</PanelBody>

				<PanelBody title={ __( 'Cache revalidation', 'dk-headless' ) }>
					<ModuleToggle
						id="revalidate"
						label={ __( 'Revalidate the frontend on changes', 'dk-headless' ) }
						help={ __( 'Posts, pages, products, terms, menus, comments, settings, forms: WordPress tells the frontend which cache tags to drop (POST /api/revalidate).', 'dk-headless' ) }
						settings={ settings }
						setModule={ setModule }
					/>
					<PanelRow>
						{ /* Подсказка — отдельно под рядом: иначе align="flex-end" опускает кнопку до низа подсказки.
						     Help goes below the row: otherwise align="flex-end" drops the button to the bottom of the help text. */ }
						<div className="headless-secret-row">
							<Flex align="flex-end" gap={ 2 }>
								<TextControl
									label={ __( 'Webhook secret', 'dk-headless' ) }
									value={ secretLocked ? '••••••••' : settings.revalidateSecret }
									disabled={ secretLocked }
									onChange={ ( v ) => update( 'revalidateSecret', v ) }
									className="headless-secret"
									__next40pxDefaultSize
									__nextHasNoMarginBottom
								/>
								{ ! secretLocked && (
									<Button variant="secondary" onClick={ () => update( 'revalidateSecret', generateSecret() ) } __next40pxDefaultSize>
										{ __( 'Generate', 'dk-headless' ) }
									</Button>
								) }
							</Flex>
							<p className="components-base-control__help">
								{ secretLocked
									? __( 'Set by HEADLESS_REVALIDATE_SECRET in wp-config.php.', 'dk-headless' )
									: __( 'Put the same value into REVALIDATE_SECRET of the frontend (.env).', 'dk-headless' ) }
							</p>
						</div>
					</PanelRow>
					<RevalidateTools enabled={ !! page.modules?.revalidate?.active } />
				</PanelBody>

				<PanelBody title={ __( 'SEO', 'dk-headless' ) } initialOpen={ false }>
					{ page.yoastActive ? (
						<Text as="p">
							{ __( 'Yoast SEO is active: the frontend takes titles, meta, Open Graph, schema and breadcrumbs from it and serves the Yoast XML sitemaps under its own domain.', 'dk-headless' ) }{ ' ' }
							<ExternalLink href={ page.sitemapUrl }>sitemap_index.xml</ExternalLink>
						</Text>
					) : (
						<Notice status="warning" isDismissible={ false }>
							{ __( 'Install Yoast SEO: the frontend reads SEO data and sitemaps from it.', 'dk-headless' ) }
						</Notice>
					) }
					{ page.graphqlActive && (
						<Text as="p" variant="muted">
							{ __( 'WPGraphQL is active: the comments and reading modules also extend the GraphQL schema.', 'dk-headless' ) }
						</Text>
					) }
				</PanelBody>
			</Panel>

			<Button variant="primary" onClick={ save } isBusy={ isSaving } disabled={ isSaving } __next40pxDefaultSize className="headless-save">
				{ __( 'Save', 'dk-headless' ) }
			</Button>
		</>
	);
};

// Mount React into the empty <div id="headless-settings"> printed by App/View/settings/general.php.
// Монтируем React в пустой <div id="headless-settings">, который выводит App/View/settings/general.php.
domReady( () => {
	const root = document.getElementById( 'headless-settings' );
	if ( root ) {
		createRoot( root ).render( <SettingsPage /> );
	}
} );
