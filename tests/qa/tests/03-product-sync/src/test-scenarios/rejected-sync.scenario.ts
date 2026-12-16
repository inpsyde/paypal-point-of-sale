import type {
	RequestUtils,
	WooCommerceApi,
} from '@inpsyde/playwright-utils/build';
import { expect } from '@inpsyde/playwright-utils/build';
import {
	test,
	requireEnv,
	createProduct,
	type CreateProductData,
	type ProductSyncStatus,
	type WcStatusLogsPage,
} from '../../../../utils';

export type RejectedSyncFixtures = {
	requestUtils: RequestUtils;
	wooCommerceApi: WooCommerceApi;
	wcStatusLogs: WcStatusLogsPage;
};

export type RejectedSyncCase = {
	title: string;
	productData: CreateProductData;
	expectedStatus: ProductSyncStatus;
	timeout?: number;
	// Runs before the product is created; what it returns is added to productData.
	beforeCreate?: (
		fixtures: RejectedSyncFixtures
	) => Promise< Partial< CreateProductData > >;
	beforeSync?: (
		fixtures: RejectedSyncFixtures,
		productId: number
	) => Promise< void >;
	afterSync?: (
		fixtures: RejectedSyncFixtures,
		productId: number
	) => Promise< void >;
	// Runs after the product is deleted, with the data it was created with.
	afterDelete?: (
		fixtures: RejectedSyncFixtures,
		productData: CreateProductData
	) => Promise< void >;
};

/**
 * A product the plugin must not sync: after a sync, the admin product list shows the
 * matching not-synced reason, and PayPal POS has no product with its name. Shared by
 * every "one property makes the product unsyncable" case (draft, private, hidden,
 * unsupported type, too many variant attributes or variants, title too long, no tax rate).
 * @param data
 */
export const testRejectedProductSync = ( data: RejectedSyncCase ) => {
	test(
		data.title,
		async ( {
			requestUtils,
			wooCommerceApi,
			wcStatusLogs,
			posUtils,
			zettleApi,
		} ) => {
			test.setTimeout( data.timeout ?? 5 * 60_000 );

			requireEnv( 'PAYPAL_POS_API_KEY' );

			const fixtures = { requestUtils, wooCommerceApi, wcStatusLogs };
			const productData = {
				...data.productData,
				...( await data.beforeCreate?.( fixtures ) ),
			};
			const product = await createProduct( wooCommerceApi, productData );

			try {
				await data.beforeSync?.( fixtures, product.id );

				await posUtils.syncAndAssertStatus(
					productData.name,
					data.expectedStatus,
					product.id
				);
				// By name, because a product that never synced has no UUID in the ID map.
				expect(
					await zettleApi.findProductByName( productData.name ),
					'Assert the product does not exist in the PayPal POS product library'
				).toBeUndefined();

				await data.afterSync?.( fixtures, product.id );
			} finally {
				await posUtils.deleteProduct( product.id );
				await zettleApi.deleteProductByName( productData.name );
				await data.afterDelete?.( fixtures, productData );
			}
		}
	);
};
