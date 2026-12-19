#!/bin/bash
#
# tests/integration/run.sh — runs the integration tests (tests/integration/*Test.php) inside the
# ddev web container of a local Joomla site, against its database.
#
# The tests and the plugin's src/ are staged in <ddev project>/publicmcp-tests/ (next to the
# docroot, so never web-served) and removed again afterwards. The tests insert only their own
# fixture rows (prefix publicmcp-fixture-) and delete exactly those, also on failure.
#
# Joomla root: PUBLICMCP_JOOMLA_DIR, else JOOMLA_DIR= in .dev-local (see bin/_common.sh).
# The ddev project is that folder or the one above it. Needs a running ddev project.
#
# Usage: bash tests/integration/run.sh [TestName ...]   (default: every *Test.php)
set -eo pipefail

repoDir="$(cd "$(dirname "${BASH_SOURCE[0]}")/../.." && pwd)"
# shellcheck source=../../bin/_common.sh
. "${repoDir}/bin/_common.sh"
if ! find_joomla_dir; then
    echo "No Joomla site configured (set PUBLICMCP_JOOMLA_DIR, or JOOMLA_DIR= in .dev-local)." >&2
    exit 2
fi
joomlaDir="${JOOMLA_DIR}"

if [ -f "${joomlaDir}/.ddev/config.yaml" ]; then
    projectDir="${joomlaDir}"
elif [ -f "$(dirname "${joomlaDir}")/.ddev/config.yaml" ]; then
    projectDir="$(dirname "${joomlaDir}")"
else
    echo "No ddev project at ${joomlaDir} or its parent (set PUBLICMCP_JOOMLA_DIR)." >&2
    exit 2
fi

docroot="${joomlaDir#"${projectDir}"}"
docroot="${docroot#/}"
stageName="publicmcp-tests"
stageDir="${projectDir}/${stageName}"

cleanup() { rm -rf "${stageDir}"; }
trap cleanup EXIT

rm -rf "${stageDir}"
mkdir -p "${stageDir}/integration"
cp -R "${repoDir}/Src/plugins/system/publicmcp/src" "${stageDir}/src"
cp "${repoDir}"/tests/integration/*.php "${stageDir}/integration/"

if [ "$#" -gt 0 ]; then
    tests=("$@")
else
    tests=()
    for f in "${repoDir}"/tests/integration/*Test.php; do
        tests+=("$(basename "${f}" .php)")
    done
fi

status=0
for t in "${tests[@]}"; do
    echo "=== ${t}"
    if ! (cd "${projectDir}" && ddev exec --dir "/var/www/html" \
        env PUBLICMCP_JOOMLA_ROOT="/var/www/html/${docroot}" \
        php "${stageName}/integration/${t}.php"); then
        echo "FAIL ${t}"
        status=1
    fi
done

exit "${status}"
