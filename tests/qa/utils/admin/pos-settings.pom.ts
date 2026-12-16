import {
	WpPage,
	expect,
	wooCommerceUrls,
} from '@inpsyde/playwright-utils/build';
import type { PosUtils } from '../helpers';

export class PosSettingsPage extends WpPage {
	url = `${ wooCommerceUrls.admin.settings.home }&tab=zettle`;

	// --- WC Settings tab ---
	wcSettingsTab = () => this.page.locator( 'a.nav-tab[href*="tab=zettle"]' );

	// --- Welcome state ---
	welcomeHeading = () =>
		this.page.getByRole( 'heading', {
			name: 'Grow your business with PayPal Point of Sale and WooCommerce',
		} );

	connectButton = () => this.page.getByRole( 'button', { name: 'Connect' } );

	// --- API credentials state ---
	authoriseHeading = () =>
		this.page.getByRole( 'heading', { name: 'Authorise connection' } );
	apiKeyInput = () => this.page.locator( '.zettle-api-key input' );
	authenticateButton = () =>
		this.page.getByRole( 'button', {
			name: 'Authenticate with PayPal Point of Sale',
		} );

	// --- Invalid credentials state ---
	authFailedHeading = () =>
		this.page.getByRole( 'heading', { name: 'Authentication failed' } );
	startOverButton = () =>
		this.page.getByRole( 'button', { name: 'Start over' } );

	// --- Sync params ---
	mergeRadio = () => this.page.locator( '#zettle-merge-products' );
	wipeRadio = () => this.page.locator( '#zettle-wipe-products' );
	includeTaxRadio = () => this.page.locator( '#zettle-include-tax-prices' );
	zeroPricesRadio = () => this.page.locator( '#zettle-zero-prices' );

	// --- Navigation buttons ---
	backButton = () => this.page.getByRole( 'button', { name: 'Back' } );
	nextButton = () => this.page.getByRole( 'button', { name: 'Next' } );
	startSyncButton = () =>
		this.page.getByRole( 'button', { name: 'Start sync' } );

	// --- Sync progress ---
	cancelButton = () => this.page.getByRole( 'button', { name: 'Cancel' } );
	completeSetupButton = () =>
		this.page.getByRole( 'button', { name: 'Complete setup' } );

	// --- Connected state ---
	productsCountText = () =>
		this.page.getByText( 'Number of products syncing:' );
	priceSyncStatusText = () => this.page.getByText( /Prices syncing:/ );
	// Opens the disconnect confirmation modal
	disconnectTrigger = () =>
		this.page.locator( '.zettle-settings-header button[name="delete"]' );
	// "Disconnect" confirm button inside the modal
	disconnectConfirm = () =>
		this.page.locator( '#zettleDisconnectModal button[name="delete"]' );
	// "Cancel" button inside the modal
	disconnectCancel = () =>
		this.page.locator( '#zettleDisconnectModal button[name="back"]' );
	disconnectModalHeading = () =>
		this.page.getByRole( 'heading', {
			name: 'Are you sure you want to disconnect?',
		} );

	// --- Assertions ---

	assertWelcomeState = async () => {
		await expect(
			this.welcomeHeading(),
			'Assert the welcome screen is shown'
		).toBeVisible();
		await expect(
			this.connectButton(),
			'Assert the welcome screen offers Connect'
		).toBeVisible();
	};

	assertApiCredentialsState = async () => {
		await expect(
			this.authoriseHeading(),
			'Assert the API credentials screen is shown'
		).toBeVisible();
		await expect(
			this.apiKeyInput(),
			'Assert the API credentials screen has the API key field'
		).toBeVisible();
		await expect(
			this.authenticateButton(),
			'Assert the API credentials screen offers Authenticate'
		).toBeVisible();
	};

	assertInvalidCredentialsState = async () => {
		await expect(
			this.authFailedHeading(),
			'Assert the Authentication failed screen is shown'
		).toBeVisible();
		await expect(
			this.startOverButton(),
			'Assert the Authentication failed screen offers Start over'
		).toBeVisible();
	};

	assertConnectedState = async () => {
		await expect(
			this.productsCountText(),
			'Assert the settings page shows the connected state with the product count'
		).toBeVisible();
	};

	assertPriceSyncDisabled = async () => {
		await expect(
			this.priceSyncStatusText(),
			'Assert the settings page shows "Prices syncing: No"'
		).toHaveText( /Prices syncing:\s*No/ );
	};

	selectMergeStrategyIfOffered = async (): Promise< void > => {
		if ( await this.mergeRadio().isVisible() ) {
			await this.page
				.locator( 'label[for="zettle-merge-products"]' )
				.click();
			await expect(
				this.mergeRadio(),
				'Assert the merge option is selected'
			).toBeChecked();
		}
	};

	submitApiKey = async ( apiKey: string ) => {
		await this.apiKeyInput().fill( apiKey );
		await this.authenticateButton().click();
	};

	connect = async ( apiKey: string, posUtils: PosUtils ) => {
		await this.visit();
		await this.assertWelcomeState();
		await this.connectButton().click();
		await this.assertApiCredentialsState();
		await this.submitApiKey( apiKey );
		// Wait for the next wizard step before checking for the merge option:
		// `selectMergeStrategyIfOffered()` uses `isVisible()`, which doesn't wait.
		await expect(
			this.authenticateButton(),
			'Assert the wizard left the API credentials screen'
		).toBeHidden();
		await expect(
			this.nextButton(),
			'Assert the wizard shows the sync options step'
		).toBeVisible();
		await this.selectMergeStrategyIfOffered();
		await this.nextButton().click();
		await this.startSyncButton().click();

		// Work the queue in the background while the UI shows the initial sync. The worker
		// is awaited below, so no `queue process` run outlives connect().
		let syncComplete = false;
		const queueWorker = ( async () => {
			while ( ! syncComplete ) {
				await posUtils.processQueue();
				await new Promise( ( resolve ) =>
					setTimeout( resolve, 1_000 )
				);
			}
		} )();

		// Wait for the screen after the sync, not for Cancel to hide: right after
		// the click, Cancel may not be shown yet, so a hidden check passes at once.
		// A failed `queue process` ends the worker; the `finally` then throws its
		// error, so connect() fails with the cause even if this wait timed out.
		try {
			await expect(
				this.completeSetupButton(),
				'Assert the initial sync finished and the wizard offers Complete setup'
			).toBeVisible( { timeout: 180_000 } );
		} finally {
			syncComplete = true;
			await queueWorker;
		}

		await this.completeSetupButton().click();
		await this.assertConnectedState();
	};

	disconnect = async () => {
		await this.disconnectTrigger().click();
		await this.disconnectModalHeading().waitFor();
		await this.disconnectConfirm().click();
		await expect(
			this.welcomeHeading(),
			'Assert disconnecting returns to the welcome screen'
		).toBeVisible();
	};

	assertTabVisible = async () => {
		await expect(
			this.wcSettingsTab(),
			'Assert the WooCommerce settings have a PayPal Point of Sale tab'
		).toBeVisible();
	};

	assertTabNotVisible = async () => {
		await expect(
			this.wcSettingsTab(),
			'Assert the WooCommerce settings have no PayPal Point of Sale tab'
		).toBeHidden();
	};
}
