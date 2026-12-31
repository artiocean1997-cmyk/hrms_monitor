const { build, Platform } = require('electron-builder');
const fs = require('fs');
const path = require('path');

function readBrand() {
  const file = path.join(__dirname, 'default-config.json');
  const saved = JSON.parse(fs.readFileSync(file, 'utf8'));
  const companyName = String(saved.companyName || '').trim() || 'HRMS';
  return companyName.replace(/[\\/:*?"<>|]/g, ' ').replace(/\s+/g, ' ').trim() || 'HRMS';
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
      nsis: {
        shortcutName: productName,
      },
    },
  });
}

main().catch((err) => {
  console.error(err);
  process.exit(1);
});
