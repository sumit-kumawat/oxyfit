#!/usr/bin/env node

const fs = require('fs');
const path = require('path');

const versionFilePath = path.join(__dirname, '..', 'version.txt');
const releaseNotesPath = path.join(__dirname, '..', 'config', 'release_notes.json');

function bumpVersion(currentVersion, bumpType = 'patch') {
  const parts = currentVersion.trim().replace(/^v/i, '').split('.').map(Number);
  if (parts.length !== 3 || parts.some(isNaN)) {
    return '1.4.6';
  }

  let [x, y, z] = parts;
  if (bumpType === 'major') {
    x += 1;
    y = 0;
    z = 0;
  } else if (bumpType === 'minor') {
    y += 1;
    z = 0;
    if (y >= 10) {
      y = 0;
      x += 1;
    }
  } else {
    z += 1;
    if (z >= 10) {
      z = 0;
      y += 1;
      if (y >= 10) {
        y = 0;
        x += 1;
      }
    }
  }

  return `${x}.${y}.${z}`;
}

try {
  const args = process.argv.slice(2);
  const bumpType = args.includes('--major') ? 'major' : (args.includes('--minor') ? 'minor' : 'patch');
  const titleArg = args.find(a => a.startsWith('--title='));
  const notesArg = args.find(a => a.startsWith('--notes='));

  let currentVersion = '1.4.6';
  if (fs.existsSync(versionFilePath)) {
    currentVersion = fs.readFileSync(versionFilePath, 'utf8').trim();
  }

  const newVersion = bumpVersion(currentVersion, bumpType);
  fs.writeFileSync(versionFilePath, `${newVersion}\n`, 'utf8');

  const updates = notesArg
    ? notesArg.slice(8).split(/[|\n]+/).map(s => s.trim()).filter(Boolean)
    : ['Latest platform improvements and fixes applied'];
  fs.writeFileSync(releaseNotesPath, JSON.stringify({
    version: newVersion,
    title: titleArg ? titleArg.slice(8).trim() : `Release v${newVersion}`,
    updates,
    releasedAt: new Date().toISOString()
  }, null, 2), 'utf8');

  console.log(`Version bumped (${bumpType}): ${currentVersion} -> ${newVersion}`);
} catch (error) {
  console.error('Error bumping version:', error);
  process.exit(1);
}
