import * as crypto from 'crypto';
import { expect } from '@inpsyde/playwright-utils/build';
import {
	test,
	requireEnv,
	createProduct,
	deleteOrder,
	canReceiveWebhooks,
	signWebhookPayload,
} from '../../utils';
import {
	posStockUpdateProduct,
	posStockMgmtDisableProduct,
	posOrderStockProduct,
	posWebhookStockProduct,
} from './src';

const WEBHOOK_ENDPOINT = '/wp-json/zettle/v1/webhook/listen';

test.describe( 'Stock Sync', () => {
	test.beforeEach( async ( { posUtils } ) => {
		await posUtils.ensurePosTestReady();

		requireEnv( 'PAYPAL_POS_API_KEY' );
		test.setTimeout( 5 * 60_000 );
	} );

	test( 'POS-587 | Stock sync - WooCommerce to PayPal POS - Stock update syncs @regression', async ( {
		wooCommerceApi,
		posUtils,
	} ) => {
		const product = await createProduct(
			wooCommerceApi,
			posStockUpdateProduct
		);

		try {
			await posUtils.syncAndAssertStatus(
				posStockUpdateProduct.name,
				'synced',
				product.id
			);

			await wooCommerceApi.updateProduct( product.id, {
				stock_quantity: 25,
			} );

			await posUtils.syncAndAssertStatus(
				posStockUpdateProduct.name,
				'synced',
				product.id
			);
			await expect
				.poll( () => posUtils.getPosStockBalance( product.id ), {
					message:
						'Assert PayPal POS stock balance is the updated WooCommerce stock (10 → 25)',
				} )
				.toBe( 25 );
		} finally {
			await posUtils.deleteProduct( product.id );
		}
	} );

	test( 'POS-588 | Stock sync - WooCommerce to PayPal POS - Disabling stock management stops inventory tracking @regression', async ( {
		wcProducts,
		wcStatusLogs,
		wooCommerceApi,
		posUtils,
	} ) => {
		const product = await createProduct(
			wooCommerceApi,
			posStockMgmtDisableProduct
		);

		try {
			await posUtils.syncAndAssertStatus(
				posStockMgmtDisableProduct.name,
				'synced',
				product.id
			);

			const posUuid = await posUtils.getPosProductUuid( product.id );
			expect(
				posUuid,
				'Assert synced product has a PayPal POS UUID in the ID map'
			).not.toBeNull();

			await wooCommerceApi.updateProduct( product.id, {
				manage_stock: false,
			} );

			await posUtils.processQueue();
			await wcProducts.visit();
			await wcProducts.assertProductSyncStatus(
				posStockMgmtDisableProduct.name,
				'synced',
				product.id
			);
			// PayPal POS still returns a stock balance after tracking stops, so the API
			// can't tell whether tracking is on. The plugin logs this line only after
			// PayPal POS accepted the stop-tracking call (SetInventoryTrackingJob).
			const logContent = await wcStatusLogs.viewLatestLogForSource(
				'paypal-point-of-sale'
			);
			expect(
				logContent,
				'Assert PayPal POS accepted the call to stop tracking this product'
			).toContain(
				`Disabled inventory tracking for WC product ${ product.id } with UUID ${ posUuid }`
			);
		} finally {
			await posUtils.deleteProduct( product.id );
		}
	} );

	test( 'POS-586 | Stock sync - WooCommerce to PayPal POS - Order reduces stock @regression', async ( {
		wcProducts,
		wooCommerceApi,
		posUtils,
	} ) => {
		const product = await createProduct(
			wooCommerceApi,
			posOrderStockProduct
		);

		try {
			await posUtils.syncAndAssertStatus(
				posOrderStockProduct.name,
				'synced',
				product.id
			);

			const order = await wooCommerceApi.createOrder( {
				// @ts-expect-error -- pw-utils CreateOrder has no status and requires fields the REST API does not; remove after the pw-utils type change (R2).
				status: 'processing',
				line_items: [ { product_id: product.id, quantity: 3 } ],
			} );

			await posUtils.processQueue();
			await wcProducts.visit();
			await wcProducts.assertProductSyncStatus(
				posOrderStockProduct.name,
				'synced',
				product.id
			);
			await expect
				.poll( () => posUtils.getPosStockBalance( product.id ), {
					message:
						'Assert PayPal POS stock balance dropped by the 3 ordered items (20 → 17)',
				} )
				.toBe( 17 );

			await deleteOrder( wooCommerceApi, order.id );
		} finally {
			await posUtils.deleteProduct( product.id );
		}
	} );

	test( 'POS-585 | Stock sync - PayPal POS to WooCommerce - Sale updates stock through the InventoryBalanceChanged webhook @critical', async ( {
		page,
		wooCommerceApi,
		posUtils,
	} ) => {
		test.skip(
			! canReceiveWebhooks(),
			'WP_BASE_URL is not publicly reachable (no ngrok) — PayPal POS cannot register the webhook'
		);

		const product = await createProduct(
			wooCommerceApi,
			posWebhookStockProduct
		);

		try {
			const { signingKey, variantUuid } =
				await test.step( 'Sync the product and register the webhook', async () => {
					await posUtils.syncAndAssertStatus(
						posWebhookStockProduct.name,
						'synced',
						product.id
					);

					const key = await posUtils.ensureWebhookRegistered();
					expect(
						key,
						'Assert webhook is registered and has a signing key'
					).toBeTruthy();

					const uuid = await posUtils.getPosVariantUuid( product.id );
					expect(
						uuid,
						'Assert synced product has a POS variant UUID in the ID map'
					).not.toBeNull();
					return { signingKey: key, variantUuid: uuid };
				} );

			await test.step( 'Send a signed InventoryBalanceChanged webhook', async () => {
				const timestamp = String( Date.now() );
				const eventPayload = JSON.stringify( {
					balanceBefore: [ { variantUuid, balance: 20 } ],
					balanceAfter: [ { variantUuid, balance: 18 } ],
				} );
				const fullPayload = JSON.stringify( {
					eventName: 'InventoryBalanceChanged',
					organizationUuid: 'test-org',
					messageId: crypto.randomUUID(),
					timestamp,
					payload: eventPayload,
				} );

				const signature = signWebhookPayload(
					timestamp,
					eventPayload,
					signingKey
				);

				const response = await page.request.post( WEBHOOK_ENDPOINT, {
					headers: {
						'Content-Type': 'application/json',
						'X-Izettle-Signature': signature,
					},
					data: fullPayload,
				} );

				await expect(
					response,
					'Assert the webhook endpoint accepted the signed event'
				).toBeOK();
			} );

			await test.step( 'Check that WooCommerce took the stock from the webhook', async () => {
				await expect
					.poll(
						async () => {
							const updated = await wooCommerceApi.getProduct(
								product.id
							);
							return updated.stock_quantity;
						},
						{
							message:
								'Assert stock quantity reflects the InventoryBalanceChanged webhook payload',
						}
					)
					.toBe( 18 );
			} );
		} finally {
			await posUtils.deleteProduct( product.id );
		}
	} );
} );
