#!/usr/bin/env node
// Writes latest-releases.json: the newest release tag of each CSWeb line
// listed in versions.json (8.1 -> v8.1.*, 8.0 -> v8.0.*), read from the
// GitHub repository at build time. Runs before every `npm run build`
// (prebuild), so the docs always show the version a clone installs today.
//
// Offline or on any error, the committed file is kept as it is and the build
// goes on: a slightly old number is better than a failed deployment.
import { execFileSync } from 'node:child_process'
import { readFileSync, writeFileSync } from 'node:fs'
import { dirname, join } from 'node:path'
import { fileURLToPath } from 'node:url'

const here = dirname(fileURLToPath(import.meta.url))
const out = join(here, '..', 'latest-releases.json')
const repo = process.env.CSWEB_REPO_URL || 'https://github.com/BOUNADRAME/csweb-community.git'
const versions = JSON.parse(readFileSync(join(here, '..', 'versions.json'), 'utf8'))

function semverKey(tag) {
  return tag.replace(/^v/, '').split('.').map(n => n.padStart(6, '0')).join('.')
}

try {
  const raw = execFileSync('git', ['ls-remote', '--tags', '--refs', repo], {
    encoding: 'utf8',
    timeout: 30000,
    stdio: ['ignore', 'pipe', 'ignore'],
  })
  const tags = raw
    .split('\n')
    .map(l => l.split('refs/tags/')[1])
    .filter(t => t && /^v\d+\.\d+\.\d+$/.test(t))

  const result = { generatedAt: new Date().toISOString().slice(0, 10), lines: {} }
  for (const v of versions.versions) {
    const line = tags
      .filter(t => t.startsWith('v' + v.version + '.'))
      .sort((a, b) => semverKey(a).localeCompare(semverKey(b)))
    const tag = line[line.length - 1]
    if (!tag) continue
    result.lines[v.version] = { tag, version: tag.slice(1), branch: v.branch, status: v.status }
  }
  if (Object.keys(result.lines).length === 0) throw new Error('no release tags found')

  // Newest cPanel package of each line (a release asset csweb-X.Y.Z-cpanel.zip).
  // The previous value is kept when GitHub's API cannot be reached.
  let previous = {}
  try { previous = JSON.parse(readFileSync(out, 'utf8')).lines || {} } catch {}
  let releases = null
  try {
    const res = await fetch('https://api.github.com/repos/BOUNADRAME/csweb-community/releases?per_page=50', {
      headers: { Accept: 'application/vnd.github+json', 'User-Agent': 'csweb-docs-build' },
      signal: AbortSignal.timeout(20000),
    })
    if (res.ok) releases = await res.json()
  } catch {}
  for (const [ver, line] of Object.entries(result.lines)) {
    let best = null
    for (const rel of releases || []) {
      if (rel.draft) continue
      for (const asset of rel.assets || []) {
        const m = asset.name.match(/^csweb-(\d+\.\d+\.\d+)-cpanel\.zip$/)
        if (!m || !m[1].startsWith(ver + '.')) continue
        if (!best || semverKey(m[1]).localeCompare(semverKey(best.version)) > 0) {
          const base = `https://github.com/BOUNADRAME/csweb-community/releases/download/${rel.tag_name}/`
          const names = (rel.assets || []).map(a => a.name)
          best = {
            version: m[1],
            zip: base + asset.name,
            sha256: names.includes(asset.name + '.sha256') ? base + asset.name + '.sha256' : null,
            pdf: names.includes('INSTALL-cPanel.pdf') ? base + 'INSTALL-cPanel.pdf' : null,
            sizeMB: Math.round(asset.size / 1048576),
          }
        }
      }
    }
    const cpanel = releases ? best : previous[ver]?.cpanel
    if (cpanel) line.cpanel = cpanel
  }

  writeFileSync(out, JSON.stringify(result, null, 2) + '\n')
  console.log('latest-releases.json:', Object.values(result.lines).map(l => l.tag + (l.cpanel ? ' (cPanel ' + l.cpanel.version + ')' : '')).join(', '))
} catch (e) {
  console.warn('latest-releases: keeping the committed file (' + e.message + ')')
}
