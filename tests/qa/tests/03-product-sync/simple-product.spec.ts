import { expect } from '@inpsyde/playwright-utils/build';
import { test, requireEnv, createProduct } from '../../utils';
import {
	posColumnTestProduct,
	posSimpleProductLifecycle,
	posDeleteMeProduct,
	posOriginalNameProduct,
	posTypeChangeProduct,
	posSkuSyncProduct,
	posUpdatedProductName,
	posSkuOnCreate,
	posSkuOnUpdate,
} from './src';

test.describe( 'Product Sync (WC → POS) - Simple product', () => {
	test.beforeEach( async ( { posUtils } ) => {
		await posUtils.ensurePosTestReady();
	} );

	test( 'POS-579 | Product sync - Product list - Sync status column appears @regression', async ( {
		wcProducts,
		wooCommerceApi,
		posUtils,
	} ) => {
		const product = await createProduct(
			wooCommerceApi,
			posColumnTestProduct
		);

		try {
			await wcProducts.assertSyncStatusColumnVisible();
		} finally {
			await posUtils.deleteProduct( product.id );
		}
	} );

	test( 'POS-581 | Product sync - Simple product - Create syncs to PayPal POS @critical', async ( {
		wooCommerceApi,
		posUtils,
	} ) => {
		test.setTimeout( 5 * 60_000 );

		requireEnv( 'PAYPAL_POS_API_KEY' );

		const product = await createProduct(
			wooCommerceApi,
			posSimpleProductLifecycle
		);

		try {
			await posUtils.syncAndAssertStatus(
				posSimpleProductLifecycle.name,
				'synced',
				product.id
			);

			await posUtils.assertDeletionUnsyncsFromPos(
				product.id,
				posSimpleProductLifecycle.name
			);
		} finally {
			await posUtils.deleteProduct( product.id );
		}
	} );

	test( 'POS-582 | Product sync - Simple product - Delete removes it from PayPal POS @regression', async ( {
		wooCommerceApi,
		posUtils,
	} ) => {
		test.setTimeout( 5 * 60_000 );

		requireEnv( 'PAYPAL_POS_API_KEY' );

		const product = await createProduct(
			wooCommerceApi,
			posDeleteMeProduct
		);

		try {
			await posUtils.syncAndAssertStatus(
				posDeleteMeProduct.name,
				'synced',
				product.id
			);

			await posUtils.assertDeletionUnsyncsFromPos(
				product.id,
				posDeleteMeProduct.name
			);
		} finally {
			await posUtils.deleteProduct( product.id );
		}
	} );

	test( 'POS-583 | Product sync - Simple product - Name and price update syncs to PayPal POS @regression', async ( {
		wooCommerceApi,
		posUtils,
	} ) => {
		test.setTimeout( 5 * 60_000 );

		requireEnv( 'PAYPAL_POS_API_KEY' );

		const product = await createProduct(
			wooCommerceApi,
			posOriginalNameProduct
		);

		try {
			await posUtils.syncAndAssertStatus(
				posOriginalNameProduct.name,
				'synced',
				product.id
			);

			await wooCommerceApi.updateProduct( product.id, {
				name: posUpdatedProductName,
				regular_price: '29.99',
			} );

			await posUtils.syncAndAssertStatus(
				posUpdatedProductName,
				'synced',
				product.id
			);

			const remoteProduct = await posUtils.getSyncedPosProduct(
				product.id
			);
			expect(
				remoteProduct,
				'Assert renamed product exists in the PayPal POS product library'
			).toBeDefined();
			// PayPal POS stores amounts in minor units (29.99 → 2999).
			expect(
				remoteProduct?.variants?.[ 0 ]?.price?.amount,
				'Assert updated price was synced to the PayPal POS product library'
			).toBe( 2999 );

			await posUtils.assertDeletionUnsyncsFromPos(
				product.id,
				posUpdatedProductName
			);
		} finally {
			await posUtils.deleteProduct( product.id );
		}
	} );

	test( 'POS-664 | Product sync - Simple product - SKU syncs and stays in sync after an update @regression', async ( {
		wooCommerceApi,
		posUtils,
		zettleApi,
	} ) => {
		test.setTimeout( 5 * 60_000 );

		requireEnv( 'PAYPAL_POS_API_KEY' );

		const PRODUCT_NAME = posSkuSyncProduct.name;

		const product = await createProduct(
			wooCommerceApi,
			posSkuSyncProduct
		);

		try {
			await posUtils.syncAndAssertStatus(
				PRODUCT_NAME,
				'synced',
				product.id
			);

			const foundAfterCreate = await posUtils.getSyncedPosProduct(
				product.id
			);
			expect(
				foundAfterCreate?.variants?.[ 0 ]?.sku,
				'Assert SKU is synced to the PayPal POS product library on create'
			).toBe( posSkuOnCreate );

			await wooCommerceApi.updateProduct( product.id, {
				sku: posSkuOnUpdate,
			} );

			await posUtils.syncAndAssertStatus(
				PRODUCT_NAME,
				'synced',
				product.id
			);

			const foundAfterUpdate = await posUtils.getSyncedPosProduct(
				product.id
			);
			expect(
				foundAfterUpdate?.variants?.[ 0 ]?.sku,
				'Assert SKU is updated in the PayPal POS product library after a product update'
			).toBe( posSkuOnUpdate );
		} finally {
			await posUtils.deleteProduct( product.id );
			await zettleApi.deleteProductByName( PRODUCT_NAME );
		}
	} );

	test( 'POS-580 | Product sync - Simple product - Type change to variable re-syncs to PayPal POS @regression', async ( {
		wooCommerceApi,
		posUtils,
	} ) => {
		test.setTimeout( 5 * 60_000 );

		requireEnv( 'PAYPAL_POS_API_KEY' );

		const product = await createProduct(
			wooCommerceApi,
			posTypeChangeProduct
		);

		try {
			await posUtils.syncAndAssertStatus(
				posTypeChangeProduct.name,
				'synced',
				product.id
			);

			await wooCommerceApi.updateProduct( product.id, {
				type: 'variable',
				attributes: [
					{
						name: 'Color',
						variation: true,
						visible: true,
						options: [ 'Red', 'Blue' ],
					},
				],
			} );

			await wooCommerceApi.createProductVariation( product.id, {
				attributes: [ { name: 'Color', option: 'Red' } ],
				regular_price: '25.00',
				manage_stock: true,
				// @ts-expect-error -- pw-utils CreateVariation has no stock_quantity yet; remove after the pw-utils type change (R2).
				stock_quantity: 5,
			} );

			await posUtils.syncAndAssertStatus(
				posTypeChangeProduct.name,
				'synced',
				product.id
			);

			// The simple product cost 20.00; the only variation costs 25.00.
			await expect
				.poll(
					async () =>
						(
							await posUtils.getSyncedPosProduct( product.id )
						)?.variants?.map(
							( variant ) => variant.price?.amount
						),
					{
						message:
							'Assert PayPal POS has the variation (25.00) instead of the simple product (20.00)',
					}
				)
				.toEqual( [ 2500 ] );

			await posUtils.assertDeletionUnsyncsFromPos(
				product.id,
				posTypeChangeProduct.name
			);
		} finally {
			await posUtils.deleteProduct( product.id );
		}
	} );
} );
