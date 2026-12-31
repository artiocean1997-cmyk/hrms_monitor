const { build, Platform } = require('electron-builder');
const { execFileSync } = require('child_process');
const fs = require('fs');
const path = require('path');

function readBrand() {
  const file = path.join(__dirname, 'default-config.json');
  const saved = JSON.parse(fs.readFileSync(file, 'utf8'));
  const companyName = String(saved.companyName || '').trim() || 'HRMS';
  return companyName.replace(/[\\/:*?"<>|]/g, ' ').replace(/\s+/g, ' ').trim() || 'HRMS';
}

async function stampWindowsIcon(context, productName) {
  if (context.electronPlatformName !== 'win32') {
    return;
  }

  const exeName = `${context.packager.appInfo.productFilename}.exe`;
  const exePath = path.join(context.appOutDir, exeName);
  const iconPath = path.join(__dirname, 'icon.ico');
  if (!fs.existsSync(exePath)) {
    throw new Error('Packed EXE not found: ' + exePath);
  }
  if (!fs.existsSync(iconPath)) {
    throw new Error('Company icon.ico not found. Run php write-default-config.php first.');
  }

  const version = context.packager.appInfo.version || '1.0.0';
  const args = [
    exePath,
    '--set-icon',
    iconPath,
    '--set-version-string',
    'FileDescription',
    productName,
    '--set-version-string',
    'ProductName',
    productName,
    '--set-version-string',
    'CompanyName',
    productName,
    '--set-version-string',
    'InternalName',
    productName,
    '--set-file-version',
    version,
    '--set-product-version',
    version,
  ];

  const rceditPath = path.join(__dirname, 'tools', 'rcedit-x64.exe');
  if (!fs.existsSync(rceditPath)) {
    throw new Error('rcedit-x64.exe not found at ' + rceditPath);
  }
  execFileSync(rceditPath, args, { stdio: 'inherit' });
  console.log('Stamped company icon on ' + exeName);
}

async function main() {
  const productName = readBrand();
  const platform = process.argv.includes('--mac')
    ? Platform.MAC
    : process.argv.includes('--linux')
      ? Platform.LINUX
      : Platform.WINDOWS;

  await build({
    targets: platform.createTarget(),
    config: {
      productName,
      extraMetadata: {
        description: productName,
      },
      afterPack: async (context) => {
        await stampWindowsIcon(context, productName);
      },
      win: {
        icon: fs.existsSync(path.join(__dirname, 'icon.ico')) ? 'icon.ico' : 'icon.png',
        signAndEditExecutable: false,
        artifactName: productName + '-HRMS-Monitor-Setup.${ext}',
      },
      nsis: {
        shortcutName: productName,
        artifactName: productName + '-HRMS-Monitor-Setup.${ext}',
        include: 'installer.nsh',
      },
    },
  });
}

main().catch((err) => {
  console.error(err);
  process.exit(1);
});
