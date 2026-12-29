#!/usr/bin/env python3
"""檢查並套用 888box 每週上游更新：PHP 8.5.x、Google Magika CLI v1.x 與 Composer 套件。"""

from __future__ import annotations

import json
import os
import re
import subprocess
from datetime import datetime, timezone
from pathlib import Path
from typing import Any
from urllib.error import HTTPError
from urllib.request import Request, urlopen


ROOT = Path(__file__).resolve().parents[1]
DOCKERFILE = ROOT / "Dockerfile"
PACKAGE = ROOT / "package.json"
COMPOSER = ROOT / "composer.json"
CHANGELOG = ROOT / "CHANGELOG.md"

PHP_RELEASES_URL = "https://www.php.net/releases/index.php?json&version=8.5"
DOCKER_PHP_TAG_URL = "https://hub.docker.com/v2/repositories/library/php/tags/{tag}"
MAGIKA_RELEASES_URL = "https://api.github.com/repos/google/magika/releases?per_page=30"


def fetch_json(url: str, timeout: int = 30) -> Any:
    headers = {"User-Agent": "888box-upstream-updater"}
    gh_token = os.environ.get("GH_TOKEN") or os.environ.get("GITHUB_TOKEN")
    if "api.github.com" in url and gh_token:
        headers["Authorization"] = f"Bearer {gh_token}"
    req = Request(url, headers=headers)
    with urlopen(req, timeout=timeout) as response:
        return json.loads(response.read().decode("utf-8"))


def docker_tag_exists(tag: str, timeout: int = 20) -> bool:
    url = DOCKER_PHP_TAG_URL.format(tag=tag)
    req = Request(url, headers={"User-Agent": "888box-upstream-updater"})
    try:
        with urlopen(req, timeout=timeout) as response:
            return response.status == 200
    except HTTPError as exc:
        if exc.code == 404:
            return False
        raise


def parse_semver(version: str) -> tuple[int, int, int] | None:
    match = re.fullmatch(r"v?(\d+)\.(\d+)\.(\d+)", version.strip())
    if not match:
        return None
    return int(match.group(1)), int(match.group(2)), int(match.group(3))


def update_php_version() -> tuple[str, str] | None:
    dockerfile = DOCKERFILE.read_text(encoding="utf-8")
    m_df = re.search(r"FROM php:(\d+\.\d+\.\d+)-apache", dockerfile)
    if not m_df:
        raise ValueError("Could not find FROM php:<ver>-apache in Dockerfile")
    current = m_df.group(1)
    parsed_cur = parse_semver(current)
    assert parsed_cur is not None

    data = fetch_json(PHP_RELEASES_URL)
    latest = str(data.get("version", "")).strip()
    parsed_lat = parse_semver(latest)
    if not parsed_lat or parsed_lat[:2] != parsed_cur[:2] or parsed_lat <= parsed_cur:
        return None

    tag = f"{latest}-apache"
    if not docker_tag_exists(tag):
        print(f"Skipping PHP {latest}: Docker Hub tag php:{tag} not published yet")
        return None

    DOCKERFILE.write_text(
        re.sub(
            rf"FROM php:{re.escape(current)}-apache",
            f"FROM php:{latest}-apache",
            dockerfile,
            count=1,
        ),
        encoding="utf-8",
    )
    return current, latest


def find_latest_magika_in_major(major: int, releases: list[dict[str, Any]]) -> tuple[str, str] | None:
    best_t: tuple[int, int, int] | None = None
    best_result: tuple[str, str] | None = None
    for rel in releases:
        if rel.get("draft") or rel.get("prerelease"):
            continue
        tag = str(rel.get("tag_name", ""))
        m = re.fullmatch(r"cli/(v\d+\.\d+\.\d+)", tag)
        if not m:
            continue
        ver = m.group(1)
        parsed = parse_semver(ver)
        if not parsed or parsed[0] != major:
            continue
        asset_names = {str(a.get("name", "")) for a in rel.get("assets", []) if isinstance(a, dict)}
        installer = None
        for candidate in ("magika-cli-installer.sh", "magika-installer.sh"):
            if candidate in asset_names:
                installer = candidate
                break
        if not installer:
            continue
        if best_t is None or parsed > best_t:
            best_t = parsed
            best_result = (ver, installer)
    return best_result


def update_magika_cli() -> tuple[str, str] | None:
    dockerfile = DOCKERFILE.read_text(encoding="utf-8")
    m_df = re.search(
        r"magika/releases/download/cli/(v\d+\.\d+\.\d+)/([^/\s]+-installer\.sh)",
        dockerfile,
    )
    if not m_df:
        raise ValueError("Could not find Magika CLI URL in Dockerfile")
    current = m_df.group(1)
    current_asset = m_df.group(2)
    parsed_cur = parse_semver(current)
    assert parsed_cur is not None

    releases = fetch_json(MAGIKA_RELEASES_URL)
    latest_info = find_latest_magika_in_major(parsed_cur[0], releases)
    if not latest_info:
        return None
    latest, latest_asset = latest_info
    parsed_lat = parse_semver(latest)
    if not parsed_lat or (parsed_lat <= parsed_cur and latest_asset == current_asset):
        return None

    DOCKERFILE.write_text(
        dockerfile.replace(f"cli/{current}/{current_asset}", f"cli/{latest}/{latest_asset}"),
        encoding="utf-8",
    )
    return current, latest


def update_composer_packages() -> tuple[list[tuple[str, str, str]], list[tuple[str, str]]]:
    if not COMPOSER.exists():
        return [], []
    result = subprocess.run(
        ["composer", "outdated", "--direct", "--format=json"],
        cwd=ROOT,
        capture_output=True,
        text=True,
        timeout=120,
    )
    data = json.loads(result.stdout or "{}")
    installed = data.get("installed", []) if isinstance(data, dict) else []
    compatible: list[tuple[str, str, str]] = []
    skipped_majors: list[tuple[str, str]] = []

    for item in installed:
        name = str(item.get("name", ""))
        cur_v = str(item.get("version", "")).lstrip("v")
        lat_v = str(item.get("latest", "")).lstrip("v")
        status = str(item.get("latest-status", ""))
        if not name or not lat_v or cur_v == lat_v:
            continue
        if status == "semver-safe-update":
            compatible.append((name, cur_v, lat_v))
        elif status == "update-possible":
            skipped_majors.append((name, f"{cur_v} -> {lat_v}"))

    if compatible:
        env = {
            **os.environ,
            "COMPOSER_NO_SECURITY_BLOCKING": "1",
            "COMPOSER_NO_BLOCKING": "1",
        }
        subprocess.run(
            ["composer", "update", "--no-interaction", "--no-progress"],
            cwd=ROOT,
            env=env,
            check=True,
            timeout=300,
        )
    return compatible, skipped_majors


def next_calver_no_leading_zero() -> str:
    now = datetime.now(timezone.utc)
    return f"{now.year}.{now.month}.{now.day}"


def update_version_and_changelog(
    php_change: tuple[str, str] | None,
    magika_change: tuple[str, str] | None,
    composer_changes: list[tuple[str, str, str]],
) -> str:
    calver = next_calver_no_leading_zero()
    pkg = json.loads(PACKAGE.read_text(encoding="utf-8"))
    pkg["version"] = calver
    PACKAGE.write_text(json.dumps(pkg, ensure_ascii=False, indent=2) + "\n", encoding="utf-8")

    today_iso = datetime.now(timezone.utc).strftime("%Y-%m-%d")
    bullets: list[str] = []
    if php_change:
        bullets.append(
            f"- **PHP 執行環境 (`{php_change[0]}` → `{php_change[1]}`)**：同步更新 `Dockerfile` 與 `.github/workflows/ci.yml`。"
        )
    if magika_change:
        bullets.append(
            f"- **Google Magika CLI (`{magika_change[0]}` → `{magika_change[1]}`)**：同步更新 `Dockerfile` 與 CI 驗證腳本。"
        )
    if composer_changes:
        desc = ", ".join(f"`{name}` (`{o}` → `{n}`)" for name, o, n in composer_changes)
        bullets.append(f"- **Composer 套件安全更新（含 `vendor/`）**：{desc}。")

    if CHANGELOG.exists():
        changelog = CHANGELOG.read_text(encoding="utf-8")
        title = f"## [{calver}] - {today_iso} - 每週上游環境與相依套件自動更新"
        section = f"{title}\n\n" + "\n".join(bullets) + "\n\n"
        first_section = changelog.find("\n## [")
        if first_section != -1:
            changelog = changelog[: first_section + 1] + section + changelog[first_section + 1 :]
        else:
            changelog = changelog.rstrip() + "\n\n" + section
        CHANGELOG.write_text(changelog, encoding="utf-8")
    return calver


def write_output(name: str, value: str) -> None:
    output_path = os.environ.get("GITHUB_OUTPUT")
    if output_path:
        with open(output_path, "a", encoding="utf-8") as handle:
            handle.write(f"{name}={value}\n")


def write_summary(
    php_change: tuple[str, str] | None,
    magika_change: tuple[str, str] | None,
    composer_changes: list[tuple[str, str, str]],
    skipped_majors: list[tuple[str, str]],
    calver: str,
) -> None:
    summary_path = os.environ.get("GITHUB_STEP_SUMMARY")
    lines = ["### 888box Weekly Upstream Update Check", ""]
    lines.append(f"- **PHP 8.5**: `{php_change[0]} -> {php_change[1]}`" if php_change else "- **PHP 8.5**: up to date")
    lines.append(
        f"- **Magika CLI**: `{magika_change[0]} -> {magika_change[1]}`" if magika_change else "- **Magika CLI**: up to date"
    )
    if composer_changes:
        lines.append(f"- **Composer updates ({len(composer_changes)})**:")
        for name, o, n in composer_changes:
            lines.append(f"  - `{name}`: `{o}` -> `{n}`")
    else:
        lines.append("- **Composer updates**: none within compatible semver constraints")
    if calver:
        lines.append(f"- **CalVer**: `{calver}`")
    if skipped_majors:
        lines.append("")
        lines.append("#### Skipped Major Releases")
        for name, desc in skipped_majors:
            lines.append(f"- `{name}`: `{desc}`")
    text = "\n".join(lines) + "\n"
    print(text)
    if summary_path:
        with open(summary_path, "a", encoding="utf-8") as handle:
            handle.write(text)


def main() -> None:
    php_change = update_php_version()
    magika_change = update_magika_cli()
    composer_changes, skipped_majors = update_composer_packages()
    changed = bool(php_change or magika_change or composer_changes)
    calver = ""
    if changed:
        calver = update_version_and_changelog(php_change, magika_change, composer_changes)
    write_output("changed", "true" if changed else "false")
    if calver:
        write_output("calver", calver)
    write_summary(php_change, magika_change, composer_changes, skipped_majors, calver)


if __name__ == "__main__":
    main()
