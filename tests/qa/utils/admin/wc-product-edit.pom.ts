import { PostEditClassic, expect, urls } from '@inpsyde/playwright-utils/build';

export type WcProductType = 'simple' | 'variable' | 'grouped' | 'external';

/**
 * WooCommerce classic product editor with PayPal POS product-data tab.
 *
 * NOTE: WooCommerceProductEdit has been contributed to @inpsyde/playwright-utils
 * (branch dev/wc-product-admin-pages) but is not yet published. Until then, the
 * product-specific editor parts live here, on top of the generic PostEditClassic.
 */
export class WcProductEditPage extends PostEditClassic {
	// ── Generic product editor ────────────────────────────────────────────────

	productTypeSelect = () => this.page.locator( '#product-type' );

	// General tab
	generalTabLink = () =>
		this.page.locator( 'a[href="#product_data-general"]' );
	regularPriceInput = () => this.page.locator( '#_regular_price' );

	// Inventory tab
	inventoryTabLink = () =>
		this.page.locator( 'a[href="#product_data-inventory"]' );
	manageStockCheckbox = () => this.page.locator( '#_manage_stock' );
	stockQuantityInput = () => this.page.locator( '#_stock' );

	visitNew = async () => {
		await this.page.goto( `${ urls.admin.post.new }product` );
		await this.page.waitForLoadState( 'load' );
	};

	visitExisting = async ( productId: number ) => {
		await this.visit( String( productId ) );
	};

	setName = async ( name: string ) => {
		await this.postTitleInput().fill( name );
	};

	setType = async ( type: WcProductType ) => {
		await this.productTypeSelect().selectOption( type );
	};

	setRegularPrice = async ( price: string ) => {
		await this.generalTabLink().click();
		await this.regularPriceInput().fill( price );
	};

	enableManageStock = async ( quantity: number ) => {
		await this.inventoryTabLink().click();
		if ( ! ( await this.manageStockCheckbox().isChecked() ) ) {
			await this.manageStockCheckbox().check();
		}
		await this.stockQuantityInput().fill( String( quantity ) );
	};

	publish = async () => {
		await this.publishPostButton().click();
		await this.page.waitForLoadState( 'load' );
		await this.page.waitForURL( /post\.php\?post=\d+&action=edit/ );
	};

	update = async () => {
		await this.publishPostButton().click();
		await expect(
			this.page.getByText( 'Product updated.' ),
			'Assert WooCommerce saved the product'
		).toBeVisible();
	};

	getProductIdFromUrl = (): number => {
		const match = this.page.url().match( /post=(\d+)/ );
		if ( ! match ) {
			throw new Error(
				`Could not extract product ID from URL: ${ this.page.url() }`
			);
		}
		return parseInt( match[ 1 ], 10 );
	};

	// ── PayPal POS product-data tab ───────────────────────────────────────────

	posTabLink = () => this.page.locator( '.zettle-integration_tab a' );
	posPanel = () => this.page.locator( '#zettle_integration_panel' );
	excludeFromSyncCheckbox = () =>
		this.page.locator( '#_zettle_exclude_from_sync' );
	barcodeInput = () => this.page.locator( '#_zettle_barcode' );

	openPosTab = async () => {
		await this.posTabLink().click();
		await expect(
			this.posPanel(),
			'Assert the PayPal POS tab of the product data is open'
		).toBeVisible();
	};

	setExcludeFromSync = async ( exclude: boolean ) => {
		await this.openPosTab();
		const cb = this.excludeFromSyncCheckbox();
		const isChecked = await cb.isChecked();
		if ( exclude && ! isChecked ) {
			await cb.check();
		}
		if ( ! exclude && isChecked ) {
			await cb.uncheck();
		}
	};
}
