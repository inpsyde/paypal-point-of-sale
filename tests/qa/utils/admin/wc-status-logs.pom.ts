import { WpPage, expect } from '@inpsyde/playwright-utils/build';

export class WcStatusLogsPage extends WpPage {
	url = '/wp-admin/admin.php?page=wc-status&tab=logs';

	sourceLink = ( source: string ) =>
		this.page.getByRole( 'link', { name: source, exact: true } );
	// Only the single file view has it, not the file list.
	logEntries = () => this.page.locator( '#logs-entries' );

	async viewLatestLogForSource( source: string ): Promise< string > {
		await this.visit();
		// The file list is sorted by date modified, newest first (WooCommerce's default).
		await this.sourceLink( source ).first().click();
		// Attached, not visible: an empty log file renders an empty section.
		await expect(
			this.logEntries(),
			`Assert the latest "${ source }" log file is open`
		).toBeAttached();

		return ( await this.logEntries().textContent() ) ?? '';
	}
}
