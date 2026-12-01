import { expect } from '@inpsyde/playwright-utils/build';
import { test, requireEnv, createProduct } from '../../utils';
import {
	rejectedSyncCases,
	posDraftProduct,
	posExcludeMeProduct,
	posNoTaxRateProduct,
	posHiddenCatalogProduct,
	posPrivateProduct,
	posNoRatesTaxClassName,
	testRejectedProductSync,
} from './src';

test.describe( 'Product Sync (WC → POS) - Sync rules', () => {
	test.beforeEach( async ( { posUtils } ) => {
		await posUtils.ensurePosTestReady();
	} );

	test( 'POS-573 | Draft product is not synced to POS @regression', async ( {
		wcProducts,
		wooCommerceApi,
		posUtils,
	} ) => {
		const product = await createProduct( wooCommerceApi, posDraftProduct );

		try {
			await wcProducts.visit( 'draft' );
			await wcProducts.assertProductSyncStatus(
				posDraftProduct.name,
				'not-published',
				product.id
			);
		} finally {
			await posUtils.deleteProduct( product.id );
		}
	} );

	test( 'POS-578 | Excluded product is removed from POS and shows Excluded status @regression', async ( {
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

	test( 'POS-650 | Product With Invalid/Unconfigured Tax Class Is Not Synced @regression', async ( {
		wcStatusLogs,
		requestUtils,
		wooCommerceApi,
		posUtils,
		zettleApi,
	} ) => {
		test.setTimeout( 5 * 60_000 );

		requireEnv( 'PAYPAL_POS_API_KEY' );

		const PRODUCT_NAME = posNoTaxRateProduct.name;

		const taxClass = await requestUtils.rest< { slug: string } >( {
			path: '/wc/v3/taxes/classes',
			method: 'POST',
			data: { name: posNoRatesTaxClassName },
		} );

		const product = await createProduct( wooCommerceApi, {
			...posNoTaxRateProduct,
			tax_class: taxClass.slug,
		} );

		try {
			await posUtils.syncAndAssertStatus(
				PRODUCT_NAME,
				'no-tax-rate',
				product.id
			);

			expect(
				await zettleApi.findProductByName( PRODUCT_NAME ),
				'Assert product with no tax rate does not exist in the PayPal POS product library'
			).toBeUndefined();

			const logContent = await wcStatusLogs.viewLatestLogForSource(
				'paypal-point-of-sale'
			);
			// The log file holds the whole day, so match this product's line
			// (ExportProductJob: "Skipping <class> <id>, not syncable because: ...").
			expect(
				logContent,
				'Assert plugin log records the "No tax rate" rejection reason for this product'
			).toMatch(
				new RegExp(
					`\\b${ product.id }, not syncable because: [^\\n]*No tax rate`
				)
			);
		} finally {
			await posUtils.deleteProduct( product.id );
			await requestUtils.rest( {
				path: `/wc/v3/taxes/classes/${ taxClass.slug }`,
				method: 'DELETE',
				params: { force: true },
			} );

			await zettleApi.deleteProductByName( PRODUCT_NAME );
		}
	} );

	test( 'POS-651 | Product With Hidden Catalog Visibility Is Not Synced @regression', async ( {
		wooCommerceApi,
		posUtils,
		zettleApi,
	} ) => {
		test.setTimeout( 5 * 60_000 );

		requireEnv( 'PAYPAL_POS_API_KEY' );

		const PRODUCT_NAME = posHiddenCatalogProduct.name;

		const product = await createProduct(
			wooCommerceApi,
			posHiddenCatalogProduct
		);

		try {
			await posUtils.syncAndAssertStatus(
				PRODUCT_NAME,
				'not-visible',
				product.id
			);

			expect(
				await zettleApi.findProductByName( PRODUCT_NAME ),
				'Assert product with hidden catalog visibility does not exist in the PayPal POS product library'
			).toBeUndefined();
		} finally {
			await posUtils.deleteProduct( product.id );
			await zettleApi.deleteProductByName( PRODUCT_NAME );
		}
	} );

	test( 'POS-665 | Product Set to Private Visibility Is Not Synced @regression', async ( {
		wooCommerceApi,
		posUtils,
		zettleApi,
	} ) => {
		test.setTimeout( 5 * 60_000 );

		requireEnv( 'PAYPAL_POS_API_KEY' );

		const PRODUCT_NAME = posPrivateProduct.name;

		const product = await createProduct(
			wooCommerceApi,
			posPrivateProduct
		);

		try {
			await posUtils.syncAndAssertStatus(
				PRODUCT_NAME,
				'not-published',
				product.id
			);

			expect(
				await zettleApi.findProductByName( PRODUCT_NAME ),
				'Assert private product does not exist in the PayPal POS product library'
			).toBeUndefined();
		} finally {
			await posUtils.deleteProduct( product.id );
			await zettleApi.deleteProductByName( PRODUCT_NAME );
		}
	} );
} );
