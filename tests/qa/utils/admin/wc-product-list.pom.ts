import { PostList, expect } from '@inpsyde/playwright-utils/build';
import { Locator } from '@playwright/test';

export type ProductSyncStatus =
	| 'synced'
	| 'not-synced'
	| 'not-published'
	| 'excluded'
	| 'unsupported-product-type'
	| 'too-many-variant-options'
	| 'too-many-variants'
	| 'no-tax-rate'
	| 'not-visible';

// The texts the PayPal POS column shows for each status of a product it doesn't sync.
const notSyncedStatusTexts: Record<
	Exclude< ProductSyncStatus, 'synced' | 'not-synced' >,
	string[]
> = {
	'not-published': [ 'Not synced', 'Not syncable', 'Not published' ],
	excluded: [ 'Excluded' ],
	'unsupported-product-type': [ 'Unsupported product type' ],
	// Zettle allows at most 3 variant option definitions per product
	// (VariantOptionDefinitionsValidator::MAXIMUM_DEFINITIONS_AMOUNT).
	'too-many-variant-options': [
		'Too many variation attributes, more than 3',
	],
	// Zettle allows at most 99 variants per product (ProductValidator::MAXIMUM_VARIANTS_AMOUNT).
	'too-many-variants': [ 'Too many variations' ],
	'no-tax-rate': [ 'Not synced', 'Not syncable', 'No tax rate' ],
	'not-visible': [ 'Not synced', 'Not syncable', 'Not visible' ],
};

/**
 * WooCommerce product admin list page with PayPal POS sync-status column assertions.
 *
 * NOTE: WooCommerceProductList has been contributed to @inpsyde/playwright-utils
 * (branch dev/wc-product-admin-pages) but is not yet published. Until then, the
 * product-specific list parts live here, on top of the generic PostList.
 */
export class WcProductsPage extends PostList {
	// ── Generic product list ──────────────────────────────────────────────────

	/**
	 * A product row matched by the product name text
	 * @param productName
	 */
	productRow = ( productName: string ): Locator =>
		this.page
			.locator( '#the-list tr.type-product' )
			.filter( { hasText: productName } );

	/**
	 * Opens the product list, optionally filtered by post status.
	 * @param postStatus For example 'draft' or 'trash'; empty for all products.
	 */
	async visit( postStatus: string = '' ): Promise< void > {
		await super.visit( 'product', postStatus );
	}

	// ── PayPal POS sync-status column ─────────────────────────────────────────

	// WP uses the column key as the <th> id; the key registered is `zettle_synced`
	syncStatusColumnHeader = () => this.page.locator( 'th#zettle_synced' );

	// By product name — may match multiple rows if previous runs left debris
	syncStatusCell = ( productName: string ): Locator =>
		this.productRow( productName ).locator( 'td.column-zettle_synced' );

	// By WP post ID — always unique, immune to duplicate-name strict-mode errors
	syncStatusCellById = ( productId: number ): Locator =>
		this.page.locator( `#post-${ productId } td.column-zettle_synced` );

	assertSyncStatusColumnVisible = async () => {
		await this.visit();
		await expect(
			this.syncStatusColumnHeader(),
			'Assert the product list has the PayPal POS sync status column'
		).toBeVisible();
	};

	assertProductSyncStatus = async (
		productName: string,
		status: ProductSyncStatus,
		productId?: number
	) => {
		const cell =
			productId !== undefined
				? this.syncStatusCellById( productId )
				: this.syncStatusCell( productName );
		const product =
			productId !== undefined
				? `WC product ${ productId }`
				: `"${ productName }"`;

		await cell
			.locator( '.loader' )
			.first()
			.waitFor( { state: 'hidden', timeout: 15_000 } );

		if ( status === 'synced' ) {
			await expect(
				cell.locator( 'b.is-synced' ),
				`Assert ${ product } shows "Synced" in the PayPal POS column`
			).toHaveText( 'Synced' );
			return;
		}
		if ( status === 'not-synced' ) {
			await expect(
				cell.locator( 'b.not-synced' ),
				`Assert ${ product } shows "Not synced" in the PayPal POS column`
			).toBeVisible();
			return;
		}
		for ( const text of notSyncedStatusTexts[ status ] ) {
			await expect(
				cell,
				`Assert ${ product } shows "${ text }" in the PayPal POS column`
			).toContainText( text );
		}
	};
}
