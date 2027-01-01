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
		await expect( this.syncStatusColumnHeader() ).toBeVisible();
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

		await cell
			.locator( '.loader' )
			.first()
			.waitFor( { state: 'hidden', timeout: 15_000 } );

		switch ( status ) {
			case 'synced':
				await expect( cell.locator( 'b.is-synced' ) ).toHaveText(
					'Synced'
				);
				break;
			case 'not-synced':
				await expect( cell.locator( 'b.not-synced' ) ).toBeVisible();
				break;
			case 'not-published':
				await expect( cell ).toContainText( 'Not synced' );
				await expect( cell ).toContainText( 'Not syncable' );
				await expect( cell ).toContainText( 'Not published' );
				break;
			case 'excluded':
				await expect( cell ).toContainText( 'Excluded' );
				break;
			case 'unsupported-product-type':
				await expect( cell ).toContainText(
					'Unsupported product type'
				);
				break;
			case 'too-many-variant-options':
				// Zettle allows at most 3 variant option definitions per product
				// (VariantOptionDefinitionsValidator::MAXIMUM_DEFINITIONS_AMOUNT).
				await expect( cell ).toContainText(
					'Too many variation attributes, more than 3'
				);
				break;
			case 'too-many-variants':
				// Zettle allows at most 99 variants per product (ProductValidator::MAXIMUM_VARIANTS_AMOUNT).
				await expect( cell ).toContainText( 'Too many variations' );
				break;
			case 'no-tax-rate':
				await expect( cell ).toContainText( 'Not synced' );
				await expect( cell ).toContainText( 'Not syncable' );
				await expect( cell ).toContainText( 'No tax rate' );
				break;
			case 'not-visible':
				await expect( cell ).toContainText( 'Not synced' );
				await expect( cell ).toContainText( 'Not syncable' );
				await expect( cell ).toContainText( 'Not visible' );
				break;
		}
	};
}
