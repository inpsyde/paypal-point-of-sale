import { expect } from '@inpsyde/playwright-utils/build';
import { test, requireEnv, createProduct } from '../../utils';
import { posShirtVariableProduct, posLastVariationProduct } from './src';

test.describe( 'Product Sync (WC → POS) - Variable product', () => {
	test.beforeEach( async ( { posUtils } ) => {
		await posUtils.ensurePosTestReady();
	} );

	test( 'POS-584 | Product sync - Variable product - Create, add a variation, delete a variation @regression', async ( {
		wcProducts,
		requestUtils,
		wooCommerceApi,
		posUtils,
		zettleApi,
	} ) => {
		test.setTimeout( 10 * 60_000 );

		requireEnv( 'PAYPAL_POS_API_KEY' );

		const product = await createProduct(
			wooCommerceApi,
			posShirtVariableProduct
		);

		// Each size has its own price (S 15.00, L 17.00, XL 19.00), so the prices
		// tell which variants PayPal POS has.
		const posVariantPrices = async () =>
			( await posUtils.getSyncedPosProduct( product.id ) )?.variants
				?.map( ( variant ) => variant.price?.amount ?? 0 )
				.sort( ( a, b ) => a - b );

		try {
			const { variationS, variationL } =
				await test.step( 'Sync the product with the S and L variations', async () => {
					const sizeS = await wooCommerceApi.createProductVariation(
						product.id,
						{
							attributes: [ { name: 'Size', option: 'S' } ],
							regular_price: '15.00',
							manage_stock: true,
							// @ts-expect-error -- pw-utils CreateVariation has no stock_quantity yet; remove after the pw-utils type change (R2).
							stock_quantity: 20,
						}
					);

					const sizeL = await wooCommerceApi.createProductVariation(
						product.id,
						{
							attributes: [ { name: 'Size', option: 'L' } ],
							regular_price: '17.00',
							manage_stock: true,
							// @ts-expect-error -- pw-utils CreateVariation has no stock_quantity yet; remove after the pw-utils type change (R2).
							stock_quantity: 15,
						}
					);

					await posUtils.syncAndAssertStatus(
						posShirtVariableProduct.name,
						'synced',
						product.id
					);
					await expect
						.poll( posVariantPrices, {
							message:
								'Assert PayPal POS has the S and L variants',
						} )
						.toEqual( [ 1500, 1700 ] );
					return { variationS: sizeS, variationL: sizeL };
				} );

			const variationXL =
				await test.step( 'Add the XL variation and sync it', async () => {
					const sizeXL = await wooCommerceApi.createProductVariation(
						product.id,
						{
							attributes: [ { name: 'Size', option: 'XL' } ],
							regular_price: '19.00',
							manage_stock: true,
							// @ts-expect-error -- pw-utils CreateVariation has no stock_quantity yet; remove after the pw-utils type change (R2).
							stock_quantity: 10,
						}
					);

					await posUtils.syncAndAssertStatus(
						posShirtVariableProduct.name,
						'synced',
						product.id
					);
					await expect
						.poll( posVariantPrices, {
							message:
								'Assert PayPal POS has the added XL variant',
						} )
						.toEqual( [ 1500, 1700, 1900 ] );
					return sizeXL;
				} );

			await test.step( 'Delete the XL variation', async () => {
				await requestUtils.rest( {
					path: `/wc/v3/products/${ product.id }/variations/${ variationXL.id }`,
					method: 'DELETE',
					params: { force: true },
				} );

				await posUtils.processQueue();
				await wcProducts.visit();
				await wcProducts.assertProductSyncStatus(
					posShirtVariableProduct.name,
					'synced',
					product.id
				);
				await expect
					.poll( posVariantPrices, {
						message:
							'Assert PayPal POS no longer has the deleted XL variant',
					} )
					.toEqual( [ 1500, 1700 ] );
			} );

			await test.step( 'Delete the last variations', async () => {
				// Read the UUID first: deleting the last variation removes the product
				// from PayPal POS and from the ID map.
				const posUuid = await posUtils.getPosProductUuid( product.id );
				expect(
					posUuid,
					'Assert synced product has a PayPal POS UUID in the ID map'
				).not.toBeNull();

				await requestUtils.rest( {
					path: `/wc/v3/products/${ product.id }/variations/${ variationS.id }`,
					method: 'DELETE',
					params: { force: true },
				} );
				await requestUtils.rest( {
					path: `/wc/v3/products/${ product.id }/variations/${ variationL.id }`,
					method: 'DELETE',
					params: { force: true },
				} );

				await posUtils.processQueue();
				await expect
					.poll( () => zettleApi.getProduct( posUuid as string ), {
						message:
							'Assert PayPal POS removed the product after its last variation was deleted',
					} )
					.toBeUndefined();
			} );

			await test.step( 'Delete the product', async () => {
				await wooCommerceApi.deleteProduct( product.id );
				await posUtils.processQueue();
				await wcProducts.visit( 'trash' );
				await wcProducts.assertProductSyncStatus(
					posShirtVariableProduct.name,
					'not-synced',
					product.id
				);
			} );
		} finally {
			await posUtils.deleteProduct( product.id );
		}
	} );

	test( 'POS-662 | Product sync - Variable product - Deleting the last variation removes it from PayPal POS @regression', async ( {
		requestUtils,
		wooCommerceApi,
		posUtils,
		zettleApi,
	} ) => {
		test.setTimeout( 5 * 60_000 );

		requireEnv( 'PAYPAL_POS_API_KEY' );

		const PRODUCT_NAME = posLastVariationProduct.name;

		const product = await createProduct(
			wooCommerceApi,
			posLastVariationProduct
		);

		try {
			const { variation, productUuidBefore } =
				await test.step( 'Sync the product with its only variation', async () => {
					const onlyVariation =
						await wooCommerceApi.createProductVariation(
							product.id,
							{
								attributes: [ { name: 'Size', option: 'S' } ],
								regular_price: '12.00',
								manage_stock: true,
								// @ts-expect-error -- pw-utils CreateVariation has no stock_quantity yet; remove after the pw-utils type change (R2).
								stock_quantity: 5,
							}
						);

					await posUtils.syncAndAssertStatus(
						PRODUCT_NAME,
						'synced',
						product.id
					);

					const productUuid = await posUtils.getPosProductUuid(
						product.id
					);
					expect(
						productUuid,
						'Assert product has a POS UUID mapping before its last onlyVariation is deleted'
					).not.toBeNull();
					return {
						variation: onlyVariation,
						productUuidBefore: productUuid,
					};
				} );

			await test.step( 'Delete the last variation', async () => {
				await requestUtils.rest( {
					path: `/wc/v3/products/${ product.id }/variations/${ variation.id }`,
					method: 'DELETE',
					params: { force: true },
				} );

				await posUtils.processQueue();

				expect(
					await zettleApi.getProduct( productUuidBefore as string ),
					'Assert product no longer exists in the PayPal POS product library once its last variation is deleted'
				).toBeUndefined();

				const productUuidAfter = await posUtils.getPosProductUuid(
					product.id
				);
				expect(
					productUuidAfter,
					'Assert no orphaned product UUID mapping remains after the last variation is deleted'
				).toBeNull();

				const variantUuidAfter = await posUtils.getPosVariantUuid(
					variation.id
				);
				expect(
					variantUuidAfter,
					'Assert no orphaned variant UUID mapping remains after the last variation is deleted'
				).toBeNull();
			} );
		} finally {
			await posUtils.deleteProduct( product.id );
			await zettleApi.deleteProductByName( PRODUCT_NAME );
		}
	} );
} );
