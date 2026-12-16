import { expect } from '@inpsyde/playwright-utils/build';
import type {
	RequestUtils,
	Plugins,
	WooCommerceUtils,
	WooCommerceApi,
} from '@inpsyde/playwright-utils/build';
import type {
	PosSettingsPage,
	WcProductsPage,
	ProductSyncStatus,
} from '../admin';
import type { ZettleApiClient, ZettleProduct } from '../api';
import { runWpCli, PriceSyncMode, type AnyCli } from './pos-cli.helper';
import { ensurePluginState } from './plugin.helper';
import { ensureWooCommerceApiKeys } from './woocommerce.helper';
import { runCleanup } from './cleanup.helper';
import { e2ePlugins } from '../../resources';

let posReadyInWorker = false;

// The queue lock expires after max_execution_time, at least 30 seconds (inpsyde.queue.locker.timeout).
const QUEUE_LOCK_WAIT = 60_000;

/**
 * PayPal POS test operations: the plugin's WP-CLI commands, its settings and ID map,
 * which REST doesn't expose, and the sync steps most tests repeat.
 */
export class PosUtils {
	cli: AnyCli;
	requestUtils: RequestUtils;
	plugins: Plugins;
	wooCommerceUtils: WooCommerceUtils;
	wooCommerceApi: WooCommerceApi;
	posSettings: PosSettingsPage;
	wcProducts: WcProductsPage;
	zettleApi: ZettleApiClient;

	constructor( fixtures: {
		cli: AnyCli;
		requestUtils: RequestUtils;
		plugins: Plugins;
		wooCommerceUtils: WooCommerceUtils;
		wooCommerceApi: WooCommerceApi;
		posSettings: PosSettingsPage;
		wcProducts: WcProductsPage;
		zettleApi: ZettleApiClient;
	} ) {
		this.cli = fixtures.cli;
		this.requestUtils = fixtures.requestUtils;
		this.plugins = fixtures.plugins;
		this.wooCommerceUtils = fixtures.wooCommerceUtils;
		this.wooCommerceApi = fixtures.wooCommerceApi;
		this.posSettings = fixtures.posSettings;
		this.wcProducts = fixtures.wcProducts;
		this.zettleApi = fixtures.zettleApi;
	}

	// ── Plugin state ──────────────────────────────────────────────────────────

	ensurePluginActive = async (): Promise< void > => {
		await ensurePluginState(
			this.requestUtils,
			this.plugins,
			e2ePlugins.paypalPos
		);
	};

	resetOnboarding = async (): Promise< void > => {
		await runWpCli( this.cli, 'zettle reset onboarding complete' );
	};

	ensurePosConnected = async (): Promise< void > => {
		const apiKey = process.env.PAYPAL_POS_API_KEY;
		if ( ! apiKey ) {
			return;
		}

		await this.posSettings.visit();
		// isVisible() doesn't wait, so first wait until the page shows either state.
		await expect(
			this.posSettings
				.productsCountText()
				.or( this.posSettings.welcomeHeading() ),
			'Assert the settings page shows the connected state or the welcome screen'
		).toBeVisible();
		if ( await this.posSettings.productsCountText().isVisible() ) {
			return;
		}

		await this.posSettings.connect( apiKey, this );
	};

	/**
	 * Cheap guard for `--no-deps` runs: makes sure the WooCommerce API keys work, the
	 * plugin is active, PayPal POS is connected and price sync is enabled. A full run
	 * already did this in the setup projects, so it runs once per worker; a failed test
	 * starts a new worker, which checks again. The other store settings come from
	 * setup:woocommerce only.
	 */
	ensurePosTestReady = async (): Promise< void > => {
		if ( posReadyInWorker ) {
			return;
		}

		// Each worker starts with the API keys from the main process, which may be stale
		// when setup:woocommerce created new ones in its own worker.
		await ensureWooCommerceApiKeys(
			this.wooCommerceUtils,
			this.wooCommerceApi
		);
		await this.ensurePluginActive();
		await this.ensurePosConnected();
		await this.ensurePriceSyncEnabled();
		posReadyInWorker = true;
	};

	// ── Queue and sync ────────────────────────────────────────────────────────

	/**
	 * Run the plugin's queued jobs. While another runner holds the queue lock (the
	 * plugin's own runner, or the worker in connect()), wait and try again, so the jobs
	 * have run when this returns. Any other error fails the test.
	 */
	processQueue = async (): Promise< void > => {
		const deadline = Date.now() + QUEUE_LOCK_WAIT;
		for (;;) {
			try {
				await runWpCli( this.cli, 'zettle queue process' );
				return;
			} catch ( error ) {
				const locked = /queue is currently locked/i.test(
					String( error )
				);
				if ( ! locked || Date.now() > deadline ) {
					throw error;
				}
				await new Promise( ( resolve ) =>
					setTimeout( resolve, 1_000 )
				);
			}
		}
	};

	syncProduct = async ( productId: number ): Promise< void > => {
		await runWpCli( this.cli, `zettle sync product ${ productId }` );
	};

	/**
	 * Trigger a sync for a product and assert the resulting status shown in the admin list —
	 * the sequence nearly every product-sync/stock-sync test ends up repeating.
	 * @param productName
	 * @param status
	 * @param productId
	 */
	syncAndAssertStatus = async (
		productName: string,
		status: ProductSyncStatus,
		productId: number
	): Promise< void > => {
		await this.syncProduct( productId );
		await this.wcProducts.visit();
		await this.wcProducts.assertProductSyncStatus(
			productName,
			status,
			productId
		);
	};

	/**
	 * Delete a WC product permanently, for test cleanup, and let the plugin process the
	 * resulting queue jobs. pw-utils' deleteProduct() only moves it to the trash (M6),
	 * so this sends the REST request with `force` itself.
	 * @param productId
	 */
	deleteProduct = async ( productId: number ): Promise< void > => {
		await runCleanup( `WC product ${ productId }`, async () => {
			await this.wooCommerceApi.wcRequest(
				'delete',
				`products/${ productId }`,
				{ force: true }
			);
			await this.processQueue();
		} );
	};

	/**
	 * Delete a product and assert the admin list shows it as not-synced afterward, and
	 * that PayPal POS no longer has it.
	 * @param productId
	 * @param productName
	 */
	assertDeletionUnsyncsFromPos = async (
		productId: number,
		productName: string
	): Promise< void > => {
		// Read the UUID first: deleting the product removes it from the ID map.
		const posUuid = await this.getPosProductUuid( productId );
		expect(
			posUuid,
			`Assert WC product ${ productId } has a PayPal POS UUID before deletion`
		).not.toBeNull();

		await this.wooCommerceApi.deleteProduct( productId );
		await this.processQueue();
		await this.wcProducts.visit( 'trash' );
		await this.wcProducts.assertProductSyncStatus(
			productName,
			'not-synced',
			productId
		);
		await expect
			.poll( () => this.zettleApi.getProduct( posUuid as string ), {
				message:
					'Assert deleted product is removed from the PayPal POS product library',
			} )
			.toBeUndefined();
	};

	// ── Settings ──────────────────────────────────────────────────────────────

	/**
	 * Read the `woocommerce_zettle_settings` option. Throws when it cannot be read.
	 */
	getZettleSettings = async (): Promise< Record< string, unknown > > => {
		const raw = await runWpCli(
			this.cli,
			'option get woocommerce_zettle_settings --format=json'
		);
		return JSON.parse( raw );
	};

	/**
	 * Read the persisted price-sync strategy — a `PriceSyncMode` value, or '' if unset.
	 * SyncModule forces this to DISABLED on every wp-admin request while the store's
	 * currency doesn't match the PayPal POS account, regardless of what's saved here.
	 */
	getPriceSyncStrategy = async (): Promise< string > => {
		const settings = await this.getZettleSettings();
		return String( settings.sync_price_strategy ?? '' );
	};

	/**
	 * Directly set the persisted price-sync strategy, simulating a merchant saving the
	 * settings form — without needing to drive the WC_Integration form field in the UI.
	 * Patches only this key, so the connection and webhook settings in the option stay as they are.
	 * `patch insert` also creates the key when it is not set yet; `patch update` would fail then.
	 * @param mode
	 */
	setPriceSyncStrategy = async ( mode: string ): Promise< void > => {
		await runWpCli(
			this.cli,
			`option patch insert woocommerce_zettle_settings sync_price_strategy '${ mode }'`
		);
	};

	/**
	 * Make sure price sync is enabled. The plugin force-persists DISABLED whenever a
	 * wp-admin request sees a currency/country/tax mismatch and never re-enables it, so a
	 * run that was aborted mid-mismatch (or a manual change) would otherwise leave every
	 * later price-dependent test running against a disabled strategy.
	 * Call after the store settings are restored, or the next admin request re-forces it.
	 */
	ensurePriceSyncEnabled = async (): Promise< void > => {
		if ( ! process.env.PAYPAL_POS_API_KEY ) {
			return;
		}

		if ( ( await this.getPriceSyncStrategy() ) !== PriceSyncMode.ENABLED ) {
			await this.setPriceSyncStrategy( PriceSyncMode.ENABLED );
		}
	};

	// ── Webhook ───────────────────────────────────────────────────────────────

	/**
	 * Read the PayPal POS webhook listener's signing key, or '' if not registered.
	 */
	getWebhookSigningKey = async (): Promise< string > => {
		const settings = await this.getZettleSettings();
		const listener = settings[ 'paypal-pos.webhook.listener' ] as
			| { signingKey?: string }
			| undefined;
		return listener?.signingKey ?? '';
	};

	ensureWebhookRegistered = async (): Promise< string > => {
		const existing = await this.getWebhookSigningKey();
		if ( existing ) {
			return existing;
		}
		await runWpCli( this.cli, 'zettle webhook register' );
		return this.getWebhookSigningKey();
	};

	// ── ID map ────────────────────────────────────────────────────────────────

	/**
	 * Look up the POS-side product UUID for a synced WC product, or null if not in the ID map.
	 * @param wcProductId
	 */
	getPosProductUuid = async (
		wcProductId: number
	): Promise< string | null > => {
		return this.getPosIdMapUuid( wcProductId, 'product' );
	};

	/**
	 * Look up the POS-side variant UUID for a synced WC product, or null if not in the ID map.
	 * @param wcProductId
	 */
	getPosVariantUuid = async (
		wcProductId: number
	): Promise< string | null > => {
		return this.getPosIdMapUuid( wcProductId, 'variant' );
	};

	/**
	 * Read the PayPal POS product a synced WC product maps to. Looks it up by the UUID in the
	 * ID map, not by name, so a leftover product from an earlier run can never match.
	 * @param wcProductId
	 */
	getSyncedPosProduct = async (
		wcProductId: number
	): Promise< ZettleProduct | undefined > => {
		const uuid = await this.getPosProductUuid( wcProductId );
		expect(
			uuid,
			`Assert WC product ${ wcProductId } has a PayPal POS UUID in the ID map`
		).not.toBeNull();
		return this.zettleApi.getProduct( uuid as string );
	};

	/**
	 * Read the PayPal POS stock balance of a synced simple WC product, by the product and
	 * variant UUIDs in the ID map. Undefined when PayPal POS has no balance for the variant.
	 * @param wcProductId
	 */
	getPosStockBalance = async (
		wcProductId: number
	): Promise< number | undefined > => {
		const productUuid = await this.getPosProductUuid( wcProductId );
		const variantUuid = await this.getPosVariantUuid( wcProductId );
		expect(
			productUuid && variantUuid,
			`Assert WC product ${ wcProductId } has PayPal POS product and variant UUIDs in the ID map`
		).toBeTruthy();
		const stock = await this.zettleApi.getProductStock(
			productUuid as string
		);
		return stock.find( ( variant ) => variant.variantUuid === variantUuid )
			?.balance;
	};

	// WP-CLI, because REST doesn't expose the plugin's ID map table.
	private getPosIdMapUuid = async (
		localId: number,
		type: 'product' | 'variant'
	): Promise< string | null > => {
		const prefix = ( await runWpCli( this.cli, 'db prefix' ) ).trim();
		const raw = await runWpCli(
			this.cli,
			`db query 'SELECT type, remote_id FROM ${ prefix }zettle_woocommerce_id_map WHERE local_id = ${ localId }' --skip-column-names`
		);
		const row = raw
			.split( '\n' )
			.map( ( line ) => line.trim() )
			.find( ( line ) => line.startsWith( `${ type }\t` ) );
		if ( ! row ) {
			return null;
		}
		const uuid = row.split( '\t' )[ 1 ]?.trim();
		return uuid || null;
	};
}
