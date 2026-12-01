/**
 * Run one cleanup step of a test. Cleanup runs in `finally`, so a failure is logged
 * instead of thrown: a thrown error would replace the error the test failed with.
 * @param description What the step cleans up, for the log line.
 * @param cleanup
 */
export async function runCleanup(
	description: string,
	cleanup: () => Promise< unknown >
): Promise< void > {
	try {
		await cleanup();
	} catch ( error ) {
		// eslint-disable-next-line no-console -- the test report shows stdout/stderr; there is no other channel for a non-failing problem.
		console.warn( `Cleanup failed: ${ description }\n${ error }` );
	}
}
