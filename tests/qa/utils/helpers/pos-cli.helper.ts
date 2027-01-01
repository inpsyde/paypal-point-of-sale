import { expect } from '@inpsyde/playwright-utils/build';
import type {
	VipCli,
	SshCli,
	WpEnvCli,
	LocalhostCli,
	DdevCli,
	RequestUtils,
	Plugins,
	WooCommerceUtils,
	WooCommerceApi,
} from '@inpsyde/playwright-utils/build';
import type { PosSettingsPage } from '../admin';
import { ensurePluginState } from './plugin.helper';
import { ensureWooCommerceApiKeys } from './woocommerce.helper';
import { e2ePlugins } from '../../resources';

export type AnyCli = VipCli | SshCli | WpEnvCli | LocalhostCli | DdevCli;

// WP-CLI only where REST has no equivalent: the `zettle` commands and the plugin's
// `woocommerce_zettle_settings` option. Use wooCommerceApi for WooCommerce data.
export async function runWpCli(
	cli: AnyCli,
	command: string
): Promise< string > {
	return ( cli as any ).execute( command );
}

export async function resetOnboarding( cli: AnyCli ): Promise< void > {
	await runWpCli( cli, 'zettle reset onboarding complete' );
}

export async function processQueue( cli: AnyCli ): Promise< void > {
	await runWpCli( cli, 'zettle queue process' ).catch( () => {} );
}

export async function syncProduct(
	cli: AnyCli,
	productId: number
): Promise< void > {
	await runWpCli( cli, `zettle sync product ${ productId }` );
}

// Mirrors Syde\PayPal\PointOfSale\Sync\PriceSyncMode.
export const PriceSyncMode = {
	ENABLED: 'gross',
	DISABLED: 'zero',
} as const;

/**
 * Read the `woocommerce_zettle_settings` option. Throws when it cannot be read.
 * @param cli
 */
export async function getZettleSettings(
	cli: AnyCli
): Promise< Record< string, unknown > > {
	const raw = await runWpCli(
		cli,
		'option get woocommerce_zettle_settings --format=json'
	);
	return JSON.parse( raw );
}

/**
 * Read the persisted price-sync strategy — a `PriceSyncMode` value, or '' if unset.
 * SyncModule forces this to DISABLED on every wp-admin request while the store's
 * currency doesn't match the PayPal POS account, regardless of what's saved here.
 * @param cli
 */
export async function getPriceSyncStrategy( cli: AnyCli ): Promise< string > {
	const settings = await getZettleSettings( cli );
	return String( settings.sync_price_strategy ?? '' );
}

/**
 * Directly set the persisted price-sync strategy, simulating a merchant saving the
 * settings form — without needing to drive the WC_Integration form field in the UI.
 * Patches only this key, so the connection and webhook settings in the option stay as they are.
 * `patch insert` also creates the key when it is not set yet; `patch update` would fail then.
 * @param cli
 * @param mode
 */
export async function setPriceSyncStrategy(
	cli: AnyCli,
	mode: string
): Promise< void > {
	await runWpCli(
		cli,
		`option patch insert woocommerce_zettle_settings sync_price_strategy '${ mode }'`
	);
}

/**
 * Make sure price sync is enabled. The plugin force-persists DISABLED whenever a
 * wp-admin request sees a currency/country/tax mismatch and never re-enables it, so a
 * run that was aborted mid-mismatch (or a manual change) would otherwise leave every
 * later price-dependent test running against a disabled strategy.
 * Call after the store settings are restored, or the next admin request re-forces it.
 * @param cli
 */
export async function ensurePriceSyncEnabled( cli: AnyCli ): Promise< void > {
	if ( ! process.env.PAYPAL_POS_API_KEY ) {
		return;
	}

	if ( ( await getPriceSyncStrategy( cli ) ) !== PriceSyncMode.ENABLED ) {
		await setPriceSyncStrategy( cli, PriceSyncMode.ENABLED );
	}
}

export async function ensurePosConnected(
	posSettings: PosSettingsPage,
	cli: AnyCli
): Promise< void > {
	const apiKey = process.env.PAYPAL_POS_API_KEY;
	if ( ! apiKey ) {
		return;
	}

	await posSettings.visit();
	// isVisible() doesn't wait, so first wait until the page shows either state.
	await expect(
		posSettings.productsCountText().or( posSettings.welcomeHeading() )
	).toBeVisible();
	if ( await posSettings.productsCountText().isVisible() ) {
		return;
	}

	await posSettings.connect( apiKey, cli );
}

let posReadyInWorker = false;

/**
 * Cheap guard for `--no-deps` runs: makes sure the WooCommerce API keys work, the
 * plugin is active, PayPal POS is connected and price sync is enabled. A full run
 * already did this in the setup projects, so it runs once per worker; a failed test
 * starts a new worker, which checks again. The other store settings come from
 * setup:woocommerce only.
 * @param fixtures
 * @param fixtures.requestUtils
 * @param fixtures.plugins
 * @param fixtures.wooCommerceUtils
 * @param fixtures.wooCommerceApi
 * @param fixtures.posSettings
 * @param fixtures.cli
 */
export async function ensurePosTestReady( fixtures: {
	requestUtils: RequestUtils;
	plugins: Plugins;
	wooCommerceUtils: WooCommerceUtils;
	wooCommerceApi: WooCommerceApi;
	posSettings: PosSettingsPage;
	cli: AnyCli;
} ): Promise< void > {
	if ( posReadyInWorker ) {
		return;
	}

	// Each worker starts with the API keys from the main process, which may be stale
	// when setup:woocommerce created new ones in its own worker.
	await ensureWooCommerceApiKeys(
		fixtures.wooCommerceUtils,
		fixtures.wooCommerceApi
	);
	await ensurePluginState(
		fixtures.requestUtils,
		fixtures.plugins,
		e2ePlugins.paypalPos
	);
	await ensurePosConnected( fixtures.posSettings, fixtures.cli );
	await ensurePriceSyncEnabled( fixtures.cli );
	posReadyInWorker = true;
}
