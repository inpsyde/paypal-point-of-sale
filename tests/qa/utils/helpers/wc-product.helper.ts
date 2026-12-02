import type { WooCommerceApi } from '@inpsyde/playwright-utils/build';
import { runCleanup } from './cleanup.helper';

export type CreateProductData = { name: string } & Record< string, unknown >;

// Generated once per worker, so leftovers of an aborted run never collide with this run's data.
const runSuffix = Date.now().toString( 36 );

/**
 * Make test data (product names, SKUs, tax class names) unique per run.
 * @param base
 * @param separator Use '-' for values that must not contain spaces, like SKUs.
 */
export function uniqueValue( base: string, separator = ' ' ): string {
	return `${ base }${ separator }${ runSuffix }`;
}

/**
 * Create a WC product for a test; defaults to a published simple product.
 * @param wooCommerceApi
 * @param data
 */
export async function createProduct(
	wooCommerceApi: WooCommerceApi,
	data: CreateProductData
): Promise< { id: number } > {
	return wooCommerceApi.createProduct( {
		type: 'simple',
		// @ts-expect-error -- pw-utils CreateProduct has no status and requires regular_price; remove after the pw-utils type change (R2).
		status: 'publish',
		...data,
	} );
}

/**
 * Delete a WC order permanently, for test cleanup.
 * @param wooCommerceApi
 * @param orderId
 */
export async function deleteOrder(
	wooCommerceApi: WooCommerceApi,
	orderId: number
): Promise< void > {
	await runCleanup( `WC order ${ orderId }`, () =>
		wooCommerceApi.deleteOrder( orderId, { force: true } )
	);
}
