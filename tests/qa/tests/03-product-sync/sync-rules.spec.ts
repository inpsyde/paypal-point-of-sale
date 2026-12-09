import { expect } from '@inpsyde/playwright-utils/build';
import { test, requireEnv, createProduct } from '../../utils';
import {
	rejectedSyncCases,
	posExcludeMeProduct,
	testRejectedProductSync,
} from './src';

test.describe( 'Product Sync (WC → POS) - Sync rules', () => {
	test.beforeEach( async ( { posUtils } ) => {
		await posUtils.ensurePosTestReady();
	} );

	test( 'POS-578 | Product sync - Sync rules - Excluded product is removed from PayPal POS @regression', async ( {
		wcProducts,
		wcProductEdit,
		wooCommerceApi,
		posUtils,
		zettleApi,
	} ) => {
		test.setTimeout( 5 * 60_000 );

		requireEnv( 'PAYPAL_POS_API_KEY' );

		const product = await createProduct(
			wooCommerceApi,
			posExcludeMeProduct
		);

		try {
			await posUtils.syncAndAssertStatus(
				posExcludeMeProduct.name,
				'synced',
				product.id
			);

			const posUuid = await posUtils.getPosProductUuid( product.id );
			expect(
				posUuid,
				'Assert synced product has a PayPal POS UUID in the ID map'
			).not.toBeNull();

			await wcProductEdit.visitExisting( product.id );
			await wcProductEdit.setExcludeFromSync( true );
			await wcProductEdit.update();

			await posUtils.processQueue();

			await wcProducts.visit();
			await wcProducts.assertProductSyncStatus(
				posExcludeMeProduct.name,
				'excluded',
				product.id
			);
			await expect
				.poll( () => zettleApi.getProduct( posUuid as string ), {
					message:
						'Assert excluded product is removed from the PayPal POS product library',
				} )
				.toBeUndefined();
		} finally {
			await posUtils.deleteProduct( product.id );
		}
	} );

	for ( const rejectedSyncCase of rejectedSyncCases ) {
		testRejectedProductSync( rejectedSyncCase );
	}
} );
