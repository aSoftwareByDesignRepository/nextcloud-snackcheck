// @ts-check
/**
 * ATLAS screenshot-matrix capture (design-system checklist §VISUAL gate).
 *
 * Drives every surface in e2e/screenshot-matrix.json through the declared
 * viewport × state × theme grid and writes PNGs into
 * .cursor/atlas-farm-v3/artifacts/snackcheck/craft/web/. The companion gate
 * .cursor/atlas-farm-v3/scripts/check-screenshot-matrix.py verifies
 * completeness — a declared cell without a real PNG fails the craft stage.
 *
 * States:
 *   populated — the live dev instance already carries real rows (catalog
 *               items, periods, logs, sites, audit events); captured as-is.
 *   empty     — honest zero-row render on a per-run empty fixture site,
 *               created through the real admin API with a unique marker,
 *               deactivated and deleted again in afterAll. No fixture rows
 *               or settings are left behind.
 *   current   — state-invariant chrome (settings underpages, my-month,
 *               hospitality — content legitimately varies by period/flag).
 *
 * Serial: theme, hospitality_enabled and multi_site_enabled are shared
 * mutable state on the one dev instance; siblings must not interleave.
 *
 * Run (from the app dir):
 *   npx playwright test -c e2e/playwright.screenshot-matrix.config.js
 */
const { test, expect, devices } = require('@playwright/test');
const { execFileSync } = require('child_process');
const fs = require('fs');
const path = require('path');
const { gotoApp } = require('./helpers/auth-guard');
const { setUserTheme, resetUserTheme } = require('./helpers/theming');
const {
	occ,
	hospitalityFlag,
	ensureHospitalityOn,
	restoreHospitality,
} = require('./helpers/hospitality');

const BASE = (process.env.E2E_BASE || process.env.BASE_URL || 'http://localhost:8081').replace(/\/$/, '');
const APP = '/index.php/apps/snackcheck';
const MANIFEST = JSON.parse(fs.readFileSync(path.join(__dirname, 'screenshot-matrix.json'), 'utf8'));
const OUT = path.resolve(__dirname, '../../../../.cursor/atlas-farm-v3/artifacts/snackcheck', MANIFEST.outDir);
const STORAGE = process.env.E2E_STORAGE_STATE
	? path.resolve(process.env.E2E_STORAGE_STATE)
	: path.resolve(__dirname, '..', '.auth', 'storage-state.json');

/** Per-run empty-catalog fixture site, created through the product API. */
const emptySite = { id: 0, name: '', code: '' };

const BASELINE_APP_CONFIG_KEYS = ['hospitality_enabled', 'hospitality_company_user_id', 'multi_site_enabled'];
const nextcloudRoot = path.resolve(__dirname, '../../..');

/** Selector that proves the intended state actually rendered. */
const READY = {
	'log': { populated: '#snk-log-catalog', empty: '.snk-empty' },
	'my-month': { current: '.snk-statement, .snk-empty' },
	'catalog': { populated: '.snk-table', empty: '.snk-empty' },
	'pulse': { populated: '#snk-restock-card', empty: '.snk-empty' },
	'periods': { populated: '.snk-table' },
	'users': { populated: '#snk-users-proxy-controls', empty: '.snk-empty' },
	'sites': { populated: '.snk-site-list' },
	'hospitality': { current: '.snk-card' },
	'audit': { populated: '.snk-table' },
	'br-report': { populated: '.snk-table' },
	'settings-access': { current: '#snk-access-form' },
	'settings-benefits': { current: '.snk-form' },
	'settings-privacy': { current: '.snk-form' },
	'settings-pulse': { current: '.snk-form' },
	'settings-digests': { current: '.snk-form' },
	'settings-unlock': { current: '.snk-form' },
	'settings-license': { current: '#snk-license-page' },
	'settings-transfer': { current: '#snk-transfer-export-card' },
	'settings-support': { current: '.snk-support-extra, .snk-support-us' },
};

const capturedFiles = [];

/** Session-bound JSON call against the app admin API (requesttoken-aware). */
async function api(page, method, apiPath, body) {
	return page.evaluate(
		async ({ method, apiPath, body }) => {
			const token =
				(typeof window.OC !== 'undefined' && window.OC.requestToken)
				|| document.querySelector('head[data-requesttoken]')?.getAttribute('data-requesttoken')
				|| '';
			const res = await fetch(apiPath, {
				method,
				credentials: 'same-origin',
				headers: {
					'Content-Type': 'application/json',
					requesttoken: token,
					'OCS-APIRequest': 'true',
				},
				body: body === undefined ? undefined : JSON.stringify(body),
			});
			const text = await res.text();
			let data = null;
			try {
				data = text ? JSON.parse(text) : null;
			} catch {
				data = { raw: text };
			}
			return { status: res.status, data };
		},
		{ method, apiPath, body },
	);
}

async function setSiteActive(page, siteId, active) {
	const res = await api(page, 'PUT', `${APP}/api/sites/${siteId}`, { active });
	expect(
		res.status,
		`site ${siteId} active=${active} → ${JSON.stringify(res.data)}`,
	).toBe(200);
}

/** Session-bound form post against the admin settings API. */
async function postAdminSettings(page, fields, label) {
	const res = await page.evaluate(async (postFields) => {
		const token =
			(typeof window.OC !== 'undefined' && window.OC.requestToken)
			|| document.querySelector('head[data-requesttoken]')?.getAttribute('data-requesttoken')
			|| '';
		const body = new URLSearchParams(postFields);
		const response = await fetch('/index.php/apps/snackcheck/api/admin/settings', {
			method: 'POST',
			credentials: 'same-origin',
			headers: { requesttoken: token, 'Content-Type': 'application/x-www-form-urlencoded' },
			body: body.toString(),
		});
		return { status: response.status, ok: response.ok, text: await response.text() };
	}, fields);
	if (!res.ok) {
		throw new Error(`${label} → HTTP ${res.status}: ${res.text.slice(0, 240)}`);
	}
}

async function setMultiSite(page, on) {
	await postAdminSettings(
		page,
		{ multiSiteEnabled: on ? '1' : '0' },
		`multi-site ${on ? 'enable' : 'restore'}`,
	);
}

async function createEmptyFixtureSite(page) {
	const marker = `${Date.now().toString(36)}${process.pid.toString(36)}`
		.toUpperCase()
		.replace(/[^A-Z0-9]/g, '');
	emptySite.name = `Atlas Matrix Empty ${marker}`;
	emptySite.code = `MX${marker}`.slice(0, 40);
	const res = await api(page, 'POST', `${APP}/api/sites`, {
		name: emptySite.name,
		code: emptySite.code,
		managerUids: [],
	});
	expect(
		res.status,
		`create empty matrix site → ${JSON.stringify(res.data)}`,
	).toBe(201);
	emptySite.id = Number(res.data?.data?.id || 0);
	expect(emptySite.id, `empty matrix site id missing → ${JSON.stringify(res.data)}`).toBeGreaterThan(0);
}

function runDockerPhp(php) {
	return execFileSync('docker', [
		'compose', 'exec', '-T', 'nextcloud', 'php', '-r', php,
	], {
		cwd: nextcloudRoot,
		encoding: 'utf8',
		timeout: 60_000,
	});
}

function normalizeSharedBaselineDbState(state) {
	const appconfig = {};
	for (const key of BASELINE_APP_CONFIG_KEYS) {
		const row = state.appconfig?.[key];
		appconfig[key] = row
			? {
				configvalue: String(row.configvalue),
				lazy: Number(row.lazy),
				type: Number(row.type),
			}
			: null;
	}
	const allow = (Array.isArray(state.allow) ? state.allow : [])
		.map((row) => ({
			id: Number(row.id),
			user_id: String(row.user_id),
			created_at: String(row.created_at),
		}))
		.sort((a, b) => a.id - b.id);
	const themeRow = state.userconfig?.themingEnabledThemes;
	return {
		user: String(state.user || ''),
		appconfig,
		allow,
		userconfig: {
			themingEnabledThemes: themeRow
				? {
					configvalue: String(themeRow.configvalue),
					lazy: Number(themeRow.lazy),
					type: Number(themeRow.type),
					flags: Number(themeRow.flags),
					indexed: String(themeRow.indexed ?? ''),
				}
				: null,
		},
	};
}

/**
 * Read the exact persisted shared baseline. NC29+ appconfig/userconfig rows
 * are loaded from the database per request (no cross-request APCu config
 * cache), so this readback is the same state the web app will see.
 */
function readSharedBaselineDbState() {
	const userPayload = Buffer.from(JSON.stringify(process.env.E2E_USER || 'admin'), 'utf8').toString('base64');
	const php = `
include "/var/www/html/config/config.php";
$c = $CONFIG;
$pdo = new PDO("mysql:host={$c["dbhost"]};dbname={$c["dbname"]}", $c["dbuser"], $c["dbpassword"]);
$p = $c["dbtableprefix"];
$user = (string)json_decode(base64_decode("${userPayload}"), true);
$out = ["user" => $user, "appconfig" => [], "allow" => [], "userconfig" => []];
foreach (["hospitality_enabled", "hospitality_company_user_id", "multi_site_enabled"] as $key) {
	$st = $pdo->prepare("SELECT configvalue, lazy, type FROM \`{$p}appconfig\` WHERE appid = ? AND configkey = ?");
	$st->execute(["snackcheck", $key]);
	$row = $st->fetch(PDO::FETCH_ASSOC);
	$out["appconfig"][$key] = $row ?: null;
}
$st = $pdo->query("SELECT id, user_id, created_at FROM \`{$p}snk_hosp_allow\` ORDER BY id");
foreach ($st as $row) {
	$out["allow"][] = [
		"id" => (int)$row["id"],
		"user_id" => (string)$row["user_id"],
		"created_at" => (string)$row["created_at"],
	];
}
$st = $pdo->prepare("SELECT configvalue, lazy, type, flags, indexed FROM \`{$p}preferences\` WHERE userid = ? AND appid = ? AND configkey = ?");
$st->execute([$user, "theming", "enabled-themes"]);
$row = $st->fetch(PDO::FETCH_ASSOC);
$out["userconfig"]["themingEnabledThemes"] = $row ?: null;
echo json_encode($out);
`;
	return normalizeSharedBaselineDbState(JSON.parse(runDockerPhp(php).trim()));
}

/**
 * Restore shared prerequisite state after the capture. The public settings
 * API intentionally refuses incomplete hospitality configuration while
 * enabled and ignores company/allowlist writes while disabled, so exact
 * restoration of a disabled incomplete baseline cannot be expressed through
 * that API. This cleanup-only restore rewrites the snapshotted rows
 * transactionally and fails loudly unless the readback matches exactly.
 */
function restoreSharedBaselineDbState(snapshot) {
	const wanted = normalizeSharedBaselineDbState(snapshot);
	const payload = Buffer.from(JSON.stringify(wanted), 'utf8').toString('base64');
	const php = `
include "/var/www/html/config/config.php";
$c = $CONFIG;
$pdo = new PDO("mysql:host={$c["dbhost"]};dbname={$c["dbname"]}", $c["dbuser"], $c["dbpassword"]);
$p = $c["dbtableprefix"];
$data = json_decode(base64_decode("${payload}"), true);
if (!is_array($data) || !isset($data["user"], $data["appconfig"], $data["allow"], $data["userconfig"])) {
	fwrite(STDERR, "invalid shared baseline restore payload\\n");
	exit(2);
}
$user = (string)$data["user"];
$pdo->beginTransaction();
try {
	foreach (["hospitality_enabled", "hospitality_company_user_id", "multi_site_enabled"] as $key) {
		$del = $pdo->prepare("DELETE FROM \`{$p}appconfig\` WHERE appid = ? AND configkey = ?");
		$del->execute(["snackcheck", $key]);
		$row = $data["appconfig"][$key] ?? null;
		if (is_array($row)) {
			$ins = $pdo->prepare("INSERT INTO \`{$p}appconfig\` (appid, configkey, configvalue, lazy, type) VALUES (?, ?, ?, ?, ?)");
			$ins->execute(["snackcheck", $key, (string)$row["configvalue"], (int)$row["lazy"], (int)$row["type"]]);
		}
	}
	$pdo->exec("DELETE FROM \`{$p}snk_hosp_allow\`");
	$ins = $pdo->prepare("INSERT INTO \`{$p}snk_hosp_allow\` (id, user_id, created_at) VALUES (?, ?, ?)");
	foreach ($data["allow"] as $row) {
		$ins->execute([(int)$row["id"], (string)$row["user_id"], (string)$row["created_at"]]);
	}
	$del = $pdo->prepare("DELETE FROM \`{$p}preferences\` WHERE userid = ? AND appid = ? AND configkey = ?");
	$del->execute([$user, "theming", "enabled-themes"]);
	$theme = $data["userconfig"]["themingEnabledThemes"] ?? null;
	if (is_array($theme)) {
		$ins = $pdo->prepare("INSERT INTO \`{$p}preferences\` (userid, appid, configkey, configvalue, lazy, type, flags, indexed) VALUES (?, ?, ?, ?, ?, ?, ?, ?)");
		$ins->execute([
			$user,
			"theming",
			"enabled-themes",
			(string)$theme["configvalue"],
			(int)$theme["lazy"],
			(int)$theme["type"],
			(int)$theme["flags"],
			(string)$theme["indexed"],
		]);
	}
	$pdo->commit();
} catch (Throwable $e) {
	if ($pdo->inTransaction()) {
		$pdo->rollBack();
	}
	fwrite(STDERR, "shared baseline restore failed: " . $e->getMessage() . "\\n");
	exit(3);
}
echo "restored shared matrix baseline\\n";
`;
	runDockerPhp(php);
	const after = readSharedBaselineDbState();
	expect(after, 'shared baseline readback differs from entry snapshot').toEqual(wanted);
}

async function enableHospitalityFixture(page) {
	const uid = process.env.E2E_USER || '';
	expect(uid, 'E2E_USER required for hospitality fixture').not.toBe('');
	await postAdminSettings(page, {
		hospitalityEnabled: '1',
		hospitalityCompanyUserId: uid,
		hospitalityAllowedUserIds: uid,
	}, 'hospitality fixture enable');
	await ensureHospitalityOn(page);
}

/** Cleanup fallback when the browser session died before the real PUT could run. */
function deactivateEmptyFixtureSiteDirect() {
	if (!emptySite.id) {
		return;
	}
	const php = `
include "/var/www/html/config/config.php";
$c = $CONFIG;
$pdo = new PDO("mysql:host={$c["dbhost"]};dbname={$c["dbname"]}", $c["dbuser"], $c["dbpassword"]);
$p = $c["dbtableprefix"];
$id = %ID%;
$code = '%CODE%';
$sel = $pdo->prepare("SELECT active FROM \`{$p}snk_sites\` WHERE id = ? AND code = ?");
$sel->execute([$id, $code]);
$active = $sel->fetchColumn();
if ($active === false) {
	fwrite(STDERR, "fixture site {$id} missing before deactivate fallback\\n");
	exit(2);
}
if ((int)$active !== 0) {
	$upd = $pdo->prepare("UPDATE \`{$p}snk_sites\` SET active = 0 WHERE id = ? AND code = ?");
	$upd->execute([$id, $code]);
}
$sel->execute([$id, $code]);
if ((int)$sel->fetchColumn() !== 0) {
	fwrite(STDERR, "fixture site {$id} still active after deactivate fallback\\n");
	exit(3);
}
echo "deactivated matrix fixture site {$id}\\n";
`
		.replace('%ID%', String(emptySite.id))
		.replace('%CODE%', emptySite.code.replace(/[^A-Z0-9]/g, ''));
	runDockerPhp(php);
}

/**
 * The product intentionally has no public DELETE /sites route (site history is
 * financial audit data). The matrix fixture is different: it is marker-scoped,
 * created empty in this run, and verified dependency-free before removal.
 */
function deleteEmptyFixtureSite() {
	if (!emptySite.id) {
		return;
	}
	const php = `
include "/var/www/html/config/config.php";
$c = $CONFIG;
$pdo = new PDO("mysql:host={$c["dbhost"]};dbname={$c["dbname"]}", $c["dbuser"], $c["dbpassword"]);
$p = $c["dbtableprefix"];
$id = %ID%;
$code = '%CODE%';
$dep = 0;
foreach (["snk_catalog_items", "snk_consumption_logs", "snk_term_devices"] as $t) {
	$st = $pdo->prepare("SELECT COUNT(*) FROM \`{$p}{$t}\` WHERE site_id = ?");
	$st->execute([$id]);
	$dep += (int)$st->fetchColumn();
}
if ($dep > 0) {
	fwrite(STDERR, "fixture site {$id} has {$dep} dependent row(s)\\n");
	exit(2);
}
$del = $pdo->prepare("DELETE FROM \`{$p}snk_sites\` WHERE id = ? AND code = ? AND active = 0");
$del->execute([$id, $code]);
if ($del->rowCount() !== 1) {
	fwrite(STDERR, "fixture site {$id} delete matched " . $del->rowCount() . " row(s)\\n");
	exit(3);
}
echo "deleted matrix fixture site {$id}\\n";
`
		.replace('%ID%', String(emptySite.id))
		.replace('%CODE%', emptySite.code.replace(/[^A-Z0-9]/g, ''));
	execFileSync('docker', [
		'compose', 'exec', '-T', 'nextcloud', 'php', '-r', php,
	], {
		cwd: path.resolve(__dirname, '../../..'),
		encoding: 'utf8',
		timeout: 60_000,
	});
	emptySite.id = 0;
}

/** Empty-driver URL: scope the surface to the empty fixture site. */
function emptyUrl(surface) {
	const base = surface.path.split('?')[0];
	return `${APP}${base}?siteId=${emptySite.id}`;
}

async function shot(page, name, meta) {
	fs.mkdirSync(OUT, { recursive: true });
	const file = path.join(OUT, name);
	await page.screenshot({ path: file, fullPage: false });
	const size = fs.statSync(file).size;
	expect(size, `${name} implausibly small (${size}B) — blank/error frame`).toBeGreaterThan(4096);
	capturedFiles.push({ file: name, ...meta });
}

test.describe('SnackCheck screenshot matrix (ATLAS §VISUAL)', () => {
	test.describe.configure({ mode: 'serial' });
	test.setTimeout(300_000);

	/** @type {import('@playwright/test').BrowserContext} */
	let ctx;
	/** @type {import('@playwright/test').Page} */
	let adminPage;
	let hospitalityPrev = '0';
	let multiSitePrev = '0';
	let sharedDbBaseline = null;
	let sharedBaselineMutated = false;

	test.beforeAll(async ({ browser }) => {
		test.skip(!process.env.E2E_USER, 'Set E2E_USER + E2E_PASS in e2e/.env');
		ctx = await browser.newContext({
			...devices['Desktop Chrome'],
			storageState: STORAGE,
		});
		adminPage = await ctx.newPage();
		await gotoApp(adminPage, `${BASE}${APP}/log?siteId=1`);
		sharedDbBaseline = readSharedBaselineDbState();
		hospitalityPrev = hospitalityFlag() ? '1' : '0';
		multiSitePrev = occ(['config:app:get', 'snackcheck', 'multi_site_enabled']).trim() === '1' ? '1' : '0';
	});

	test.afterAll(async () => {
		const page = adminPage;
		const pageUsable = !!(page && !page.isClosed());
		const cleanupErrors = [];
		// Restore flags and remove the per-run fixture before theme reset — the
		// shared instance must come back as we found it even if a capture failed.
		// The exact fixture-row/setting restoration does not depend on browser
		// survival; browser-independent fallbacks still run after a page crash.
		try {
			if (pageUsable) {
				await restoreHospitality(page, hospitalityPrev).catch((error) => {
					cleanupErrors.push(`hospitality restore: ${error.message}`);
				});
			} else {
				try {
					occ(['config:app:set', 'snackcheck', 'hospitality_enabled', `--value=${hospitalityPrev}`]);
				} catch (error) {
					cleanupErrors.push(`hospitality occ restore: ${error.message}`);
				}
			}
			if (sharedBaselineMutated && sharedDbBaseline) {
				try {
					restoreSharedBaselineDbState(sharedDbBaseline);
				} catch (error) {
					cleanupErrors.push(`hospitality baseline restore: ${error.message}`);
				}
			}
			if (emptySite.id) {
				let deactivated = false;
				if (pageUsable) {
					await setSiteActive(page, emptySite.id, false)
						.then(() => {
							deactivated = true;
						})
						.catch((error) => {
							cleanupErrors.push(`empty-site deactivate: ${error.message}`);
						});
				}
				if (!deactivated) {
					try {
						deactivateEmptyFixtureSiteDirect();
					} catch (error) {
						cleanupErrors.push(`empty-site deactivate fallback: ${error.message}`);
					}
				}
				try {
					deleteEmptyFixtureSite();
				} catch (error) {
					cleanupErrors.push(`empty-site delete: ${error.message}`);
				}
			}
			if (pageUsable) {
				await setMultiSite(page, multiSitePrev === '1').catch((error) => {
					cleanupErrors.push(`multi-site restore: ${error.message}`);
				});
				await resetUserTheme(page).catch((error) => {
					cleanupErrors.push(`theme reset: ${error.message}`);
				});
			} else {
				try {
					occ(['config:app:set', 'snackcheck', 'multi_site_enabled', `--value=${multiSitePrev}`]);
					occ(['user:setting', process.env.E2E_USER || 'admin', 'theming', 'enabled-themes', '--delete']);
				} catch (error) {
					cleanupErrors.push(`browserless flag/theme restore: ${error.message}`);
				}
			}
		} finally {
			fs.mkdirSync(OUT, { recursive: true });
			fs.writeFileSync(
				path.join(OUT, '_screenshot-matrix-manifest.json'),
				JSON.stringify(
					{ lane: 'ds_chrome', stage: 'craft', spec: 'capture-screenshot-matrix', shots: capturedFiles },
					null,
					2,
				),
			);
			if (ctx) {
				await ctx.close().catch(() => {});
			}
		}
		if (cleanupErrors.length > 0) {
			throw new Error(`screenshot-matrix cleanup failed: ${cleanupErrors.join('; ')}`);
		}
	});

	test('fixture: create empty site + pin hospitality', async () => {
		const needsEmpty = MANIFEST.surfaces.some((s) => (s.states || []).includes('empty'));
		const needsHosp = MANIFEST.surfaces.some((s) => s.needsHospitality);
		if (needsEmpty) {
			sharedBaselineMutated = true;
			await setMultiSite(adminPage, true);
			await createEmptyFixtureSite(adminPage);
		}
		if (needsHosp) {
			sharedBaselineMutated = true;
			await enableHospitalityFixture(adminPage);
		}
	});

	for (const surface of MANIFEST.surfaces) {
		for (const state of surface.states || ['current']) {
			test(`${surface.id} ${state} — viewport sweep`, async () => {
				const url = state === 'empty' && surface.emptyDriver === 'emptySite'
					? emptyUrl(surface)
					: `${APP}${surface.path}`;
				const ready = (READY[surface.id] || {})[state] || '#snk-main-content';
				for (const vp of MANIFEST.viewports) {
					await adminPage.setViewportSize({ width: vp.width, height: vp.height });
					await gotoApp(adminPage, `${BASE}${url}`);
					if (surface.needsHospitality) {
						// A sibling lane may have flipped the flag mid-run — re-pin.
						expect(
							adminPage.url(),
							'hospitality page redirected — flag raced off',
						).toContain('/apps/snackcheck/hospitality');
					}
					await adminPage.waitForSelector(ready, { timeout: 30_000 });
					await shot(
						adminPage,
						`${MANIFEST.prefix}-${surface.id}-${state}-${vp.name}.png`,
						{ surface: surface.id, state, viewport: vp.name },
					);
				}
			});
		}
	}

	test('dark cells — desktop', async () => {
		await adminPage.setViewportSize({ width: 1280, height: 800 });
		sharedBaselineMutated = true;
		await setUserTheme(adminPage, 'dark');
		try {
			for (const surface of MANIFEST.surfaces.filter((s) => s.dark)) {
				const firstState = (surface.states || ['current'])[0];
				const url = `${APP}${surface.path}`;
				const ready = (READY[surface.id] || {})[firstState] || '#snk-main-content';
				await gotoApp(adminPage, `${BASE}${url}`);
				if (surface.needsHospitality) {
					expect(
						adminPage.url(),
						'hospitality page redirected — flag raced off',
					).toContain('/apps/snackcheck/hospitality');
				}
				await adminPage.waitForSelector(ready, { timeout: 30_000 });
				await shot(
					adminPage,
					`${MANIFEST.prefix}-${surface.id}-${firstState}-desktop-dark.png`,
					{ surface: surface.id, state: firstState, viewport: 'desktop', theme: 'dark' },
				);
			}
		} finally {
			await resetUserTheme(adminPage);
		}
	});
});
