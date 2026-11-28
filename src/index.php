<?php
$instanceName = getenv('INSTANCE_NAME') ?: 'Houdini Package Registry';
$dataPath = getenv('DATA_PATH');

if ($dataPath === false || $dataPath === '' || !is_dir($dataPath)) {
	http_response_code(500);
	exit('Fatal error: DATA_PATH is not configured or does not exist.');
}

$adminUser = getenv('ADMIN_USER') ?: '';
$adminPass = getenv('ADMIN_PASS') ?: '';
$readToken = getenv('READ_TOKEN') ?: '';

$baseUrl = getenv('BASE_URL') ?: (
	((!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off') ? 'https' : 'http')
	. '://' . $_SERVER['HTTP_HOST']
);

function isAdminAuthenticated(): bool {
	global $adminUser, $adminPass;

	return ($adminUser === '' && $adminPass === '')
		|| (
			$adminUser !== ''
			&& $adminPass !== ''
			&& isset($_SERVER['PHP_AUTH_USER'], $_SERVER['PHP_AUTH_PW'])
			&& hash_equals($adminUser, $_SERVER['PHP_AUTH_USER'])
			&& hash_equals($adminPass, $_SERVER['PHP_AUTH_PW'])
		);
}

function isReadAuthenticated(): bool {
	global $readToken;

	return $readToken === '' || 
		isset($_GET['token']) && hash_equals($readToken, $_GET['token']);
}

function requireAdmin(): void {
	if (!isAdminAuthenticated()) {
		header('WWW-Authenticate: Basic realm="' . $instanceName . '"');
		http_response_code(401);
		exit('Authentication required.');
	}
}

function requireReadAccess(): void {
	if (!isReadAuthenticated()) {
		http_response_code(401);
		exit('Authentication required.');
	}
}

function requireReadAccessOrAdmin(): void {
	if (!isReadAuthenticated() && !isAdminAuthenticated()) {
		header('WWW-Authenticate: Basic realm="' . $instanceName . '"');
		http_response_code(401);
		exit('Authentication required.');
	}
}

$indexFile = $dataPath . '/index.json';
if (!file_exists($indexFile) || filesize($indexFile) === 0) {
	file_put_contents($indexFile, '[]', LOCK_EX);
}
$packages = json_decode(file_get_contents($indexFile), true);

$url = parse_url($_SERVER['REQUEST_URI'], PHP_URL_PATH);

if (preg_match('#^/files/([a-f0-9]{64})/([^/]+)$#', $url, $matches)) {
	requireReadAccess();

	$hash = $matches[1];
	$filename = basename(rawurldecode($matches[2]));
	$filePath = $dataPath . '/files/' . $hash;

	if (!is_file($filePath)) {
		http_response_code(404);
		exit("File not found.");
	}

	header('Content-Type: application/zip');
	header('Content-Length: ' . filesize($filePath));
	header('Content-Disposition: attachment; filename="' . str_replace('"', '', $filename) . '"');

	readfile($filePath);
	exit;
}

if (preg_match('#^/delete/(\d+)$#', $url, $matches)) {
	requireAdmin();

	if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
		http_response_code(405);
		exit("Method not allowed.");
	}

	$id = (int)$matches[1];

	if (!isset($packages[$id])) {
		http_response_code(404);
		exit("Package not found.");
	}

	$hash = $packages[$id]['sha256hash'] ?? null;

	unset($packages[$id]);
	$packages = array_values($packages);

	file_put_contents(
		$indexFile,
		json_encode($packages, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES),
		LOCK_EX
	);

	unlink($dataPath . '/files/' . $hash);

	header('Location: /');
	exit;
}

switch ($url) {
	case "/":
		if ($_SERVER['REQUEST_METHOD'] === 'POST') {
			requireAdmin();

			$hasFile = isset($_FILES['file']) && $_FILES['file']['error'] !== UPLOAD_ERR_NO_FILE;

			$displayName = trim($_POST['display_name'] ?? '');
			$infoUrl = trim($_POST['info_url'] ?? '');
			$description = trim($_POST['description'] ?? '');

			if ($displayName === '') {
				http_response_code(400);
				exit("Display name is required.");
			}

			if(!$hasFile) {
				http_response_code(400);
				exit("File is required.");
			}

			$tempFile = tempnam(sys_get_temp_dir(), 'package_');

			if ($_FILES['file']['error'] !== UPLOAD_ERR_OK ||
				!move_uploaded_file($_FILES['file']['tmp_name'], $tempFile)) {
				http_response_code(400);
				exit("File upload failed.");
			}

			$hash = hash_file('sha256', $tempFile);

			$fileSize = filesize($tempFile);

			$zip = new ZipArchive();

			if ($zip->open($tempFile) !== true) {
				unlink($tempFile);
				http_response_code(400);
				exit("Invalid ZIP file.");
			}

			$installedSize = 0;
			$manifest = null;
			$packageName = null;

			for ($i = 0; $i < $zip->numFiles; $i++) {
				$entry = $zip->statIndex($i);

				if ($entry === false) {
					continue;
				}

				$installedSize += $entry['size'];

				if (preg_match('#^([^/]+)\.json$#i', $entry['name'], $matches)) {
					$contents = $zip->getFromIndex($i);
					$candidate = json_decode($contents, true);

					if (is_array($candidate) && !empty($candidate['version'])) {
						$manifest = $candidate;
						$packageName = $matches[1];
					}
				}
			}

			$zip->close();

			if (!$manifest || empty($manifest['version'])) {
				unlink($tempFile);
				http_response_code(400);
				exit("Could not find valid package metadata in ZIP.");
			}

			$filesDir = $dataPath . '/files';

			if (!is_dir($filesDir)) {
				mkdir($filesDir, 0755, true);
			}

			$destination = $filesDir . '/' . $hash;

			if (!file_exists($destination)) {
				if (!rename($tempFile, $destination)) {
					unlink($tempFile);
					http_response_code(500);
					exit("Could not store ZIP file.");
				}
			} else {
				unlink($tempFile);
			}

			$packages[] = [
				'name' => $packageName,
				'display_name' => $displayName,
				'url' => '/files/' . $hash . '/' . rawurlencode($packageName . '.zip'),
				'file_size' => $fileSize,
				'installed_size' => $installedSize,
				'sha256hash' => $hash,
				'content_type' => 'application/zip',
				'version' => $manifest['version'],
				'info_url' => $infoUrl,
				'description' => $description,
			];

			file_put_contents(
				$indexFile,
				json_encode($packages, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES),
				LOCK_EX
			);

			header('Location: /');
			exit;
		} else {
			requireReadAccessOrAdmin();
			?>
			<!DOCTYPE html>
			<html>
				<head>
					<title><?= htmlspecialchars($instanceName) ?></title>
					<meta charset="utf-8">
					<meta name="viewport" content="width=device-width, initial-scale=1">
					<style>
						* {
							box-sizing: border-box;
						}

						body {
							margin: 0;
							padding: 40px 24px;
							background: #111318;
							color: #e5e7eb;
							font-family: system-ui, -apple-system, sans-serif;
							font-size: 14px;
						}

						body > h1,
						body > h2,
						body > h3,
						body > p,
						body > form,
						body > table {
							max-width: 1200px;
							margin-left: auto;
							margin-right: auto;
						}

						h1 {
							font-size: 26px;
							margin-bottom: 36px;
							letter-spacing: -0.5px;
						}

						h2 {
							font-size: 18px;
							margin-top: 36px;
							margin-bottom: 16px;
						}

						h3 {
							font-size: 12px;
							margin-top: 36px;
							margin-bottom: 12px;
						}

						p {
							margin: 16px auto 0;
							color: #9ca3af;
							font-size: 12px;
						}

						form {
							background: #1a1d24;
							border: 1px solid #2b303b;
							border-radius: 10px;
							padding: 24px;
						}

						input,
						textarea {
							display: block;
							width: 100%;
							max-width: 600px;
							padding: 10px 12px;
							margin-top: 8px;
							background: #111318;
							border: 1px solid #343a46;
							border-radius: 6px;
							color: #e5e7eb;
							font: inherit;
						}

						textarea {
							min-height: 90px;
							resize: vertical;
						}

						input:focus,
						textarea:focus {
							outline: none;
							border-color: #818cf8;
						}

						input[type="file"] {
							padding: 8px;
						}

						button {
							padding: 9px 16px;
							background: #6366f1;
							border: 0;
							border-radius: 6px;
							color: white;
							font: inherit;
							font-weight: 600;
							cursor: pointer;
						}

						button:hover {
							background: #4f46e5;
						}

						table {
							width: 100%;
							border-collapse: collapse;
							background: #1a1d24;
							border: 1px solid #2b303b;
							border-radius: 10px;
							overflow: hidden;
						}

						th,
						td {
							padding: 13px 16px;
							text-align: left;
							border-bottom: 1px solid #2b303b;
							vertical-align: middle;
						}

						th {
							background: #20242d;
							color: #9ca3af;
							font-size: 12px;
							text-transform: uppercase;
							letter-spacing: 0.5px;
						}

						tr:last-child td {
							border-bottom: none;
						}

						tbody tr:hover {
							background: #20242d;
						}

						a {
							color: #a5b4fc;
							text-decoration: none;
						}

						a:hover {
							text-decoration: underline;
						}

						td form {
							padding: 0;
							background: none;
							border: none;
						}

						td button {
							background: #3b2026;
							color: #fca5a5;
							padding: 6px 10px;
						}

						td button:hover {
							background: #7f1d1d;
							color: white;
						}

						@media (max-width: 800px) {
							body {
								padding: 24px 12px;
							}

							table {
								display: block;
								overflow-x: auto;
								white-space: nowrap;
							}
						}
					</style>
				</head>
				<body>
					<h1><?= htmlspecialchars($instanceName) ?></h1>

					<h2>Package Index URL</h2>

					<h3>
						<a href="<?= htmlspecialchars($baseUrl . '/index.json' . ($readToken !== '' ? '?token=' . urlencode($readToken) : '')) ?>">
							<?= htmlspecialchars($baseUrl . '/index.json' . ($readToken !== '' ? '?token=' . urlencode($readToken) : '')) ?>
						</a>
					</h3>

					<h2>Add Package</h2>

					<form method="POST" action="/" enctype="multipart/form-data">
						<p>Display name:</p>
						<input name="display_name" placeholder="Display name" required>

						<p>Info URL:</p>
						<input name="info_url" type="url" placeholder="Info URL">

						<p>Description:</p>
						<textarea name="description" placeholder="Description"></textarea>

						<p>ZIP file:</p>
						<input type="file" name="file" accept=".zip" required>

						<p><button type="submit">Add Package</button></p>
					</form>

					<h2>Packages</h2>

					<table>
						<thead>
							<tr>
								<th>Name</th>
								<th>Display Name</th>
								<th>Version</th>
								<th>Description</th>
								<th>Info URL</th>
								<th>Download</th>
								<th>Delete</th>
							</tr>
						</thead>
						<tbody>
							<?php foreach ($packages as $id => $package): ?>
								<tr>
									<td><?= htmlspecialchars($package['name']) ?></td>
									<td><?= htmlspecialchars($package['display_name']) ?></td>
									<td><?= htmlspecialchars($package['version']) ?></td>
									<td><?= htmlspecialchars($package['description']) ?></td>
									<td><a href="<?= htmlspecialchars($package['info_url']) ?>">Info</a></td>
									<td>
										<a href="<?= $baseUrl . $package['url'] . ($readToken !== '' ? '?token=' . $readToken : '') ?>">
											Download
										</a>
									</td>
									<td>
										<form method="POST" action="/delete/<?= rawurlencode($id) ?>">
											<button type="submit">Delete</button>
										</form>
									</td>
								</tr>
							<?php endforeach; ?>
						</tbody>
					</table>

					<p>
						Powered by <a href="https://github.com/Apostolis-Triantafyllou/HoudiniPackageRegistry" target="_blank" rel="noopener noreferrer">Apostolis-Triantafyllou/HoudiniPackageRegistry</a>.
					</p>
				</body>
			</html>
		<?php }
		break;
	case "/index.json":
		requireReadAccessOrAdmin();

		$outputPackages = $packages;

		foreach ($outputPackages as &$package) {
			if (str_starts_with($package['url'], '/')) {
				$package['url'] = $baseUrl . $package['url'] . ($readToken !== '' ? '?token=' . $readToken : '');

				$package['checksum'] = 'sha-256=' . base64_encode(hex2bin($package['sha256hash']));
				unset($package['sha256hash']);
			}
		}
		unset($package);

		header('Content-Type: application/json');

		echo json_encode([
			'packages' => $outputPackages,
			'additional_server_urls' => []
		]);

		exit;
		break;

	default:
		http_response_code(404);
		exit("Not found");
}
?>