import assert from 'node:assert/strict';
import { createHash } from 'node:crypto';
import { lstatSync, readFileSync, readdirSync } from 'node:fs';
import { join } from 'node:path';
import { fileURLToPath } from 'node:url';

const root = fileURLToPath(new URL('../../../', import.meta.url));
const sha = content => createHash('sha256').update(content).digest('hex');
function csv(file) {
  return readFileSync(join(root, file), 'utf8').trimEnd().split(/\r?\n/).slice(1).map(line => {
    assert.match(line, /^"(?:[^"]|"")*"(?:,"(?:[^"]|"")*")*$/);
    return line.slice(1, -1).split('","').map(value => value.replaceAll('""', '"'));
  });
}

const inventory = csv('audit/FILE_INVENTORY.csv');
const original = new Map(inventory.map(([path,,,bytes,,hash]) => [path, { bytes, hash }]));
const protectedFiles = csv('engineering/preservation/PROTECTED_SOURCE_HASHES.csv');
assert.equal(inventory.length, 6489);
assert.equal(original.size, 6489);
assert.equal(protectedFiles.length, 6426);
assert.equal(new Set(protectedFiles.map(([path]) => path)).size, 6426);
const observed = new Map();
const missing = [];
const modified = [];
for (const [relative, expected] of original) {
  try {
    const file = join(root, relative);
    const info = lstatSync(file);
    if (!info.isFile()) {
      modified.push(relative);
      continue;
    }
    const bytes = readFileSync(file);
    const actual = { bytes: String(bytes.length), hash: sha(bytes) };
    observed.set(relative, actual);
    if (actual.bytes !== expected.bytes || actual.hash !== expected.hash) modified.push(relative);
  } catch (error) {
    if (error.code !== 'ENOENT') throw error;
    missing.push(relative);
  }
}
const protectedDifferences = protectedFiles.flatMap(([relative, bytes, hash]) =>
  observed.get(relative)?.bytes === bytes && observed.get(relative)?.hash === hash ? [] : [relative]);
const originalDirectories = readFileSync(join(root, 'audit/BASELINE_DIRECTORIES.txt'), 'utf8').trimEnd().split(/\r?\n/);
assert.equal(new Set(originalDirectories).size, 936);
const missingDirectories = originalDirectories.filter(relative =>
  !lstatSync(join(root, relative), { throwIfNoEntry: false })?.isDirectory());
const additions = [];
function enumerate(prefix = '') {
  for (const entry of readdirSync(join(root, prefix), { withFileTypes: true })) {
    const relative = prefix ? prefix+'/'+entry.name : entry.name;
    if (!prefix && ['.git', 'audit', '.local-snapshot'].includes(entry.name)) continue;
    if (entry.isDirectory()) enumerate(relative);
    else if (!original.has(relative)) additions.push(relative);
  }
}
enumerate();
console.log(JSON.stringify({
  originalChecked: original.size, originalMatched: original.size - missing.length - modified.length,
  missing, modified, originalDirectories: originalDirectories.length, missingDirectories,
  protectedChecked: protectedFiles.length,
  protectedMatched: protectedFiles.length - protectedDifferences.length, protectedDifferences,
  extraWorkspacePaths: additions.sort(),
}, null, 2));
process.exitCode = Number(missing.length > 0 || modified.length > 0 || missingDirectories.length > 0 || protectedDifferences.length > 0);
