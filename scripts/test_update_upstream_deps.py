#!/usr/bin/env python3
"""Unit tests for 888box automated weekly upstream updater."""

from __future__ import annotations

import importlib.util
import json
import shutil
import tempfile
import unittest
from pathlib import Path
from unittest import mock


ROOT = Path(__file__).resolve().parents[1]
UPDATER_PATH = ROOT / "scripts/update-upstream-deps.py"


def load_updater():
    spec = importlib.util.spec_from_file_location("update_upstream_deps", UPDATER_PATH)
    module = importlib.util.module_from_spec(spec)
    spec.loader.exec_module(module)
    return module


class Update888BoxUpstreamTest(unittest.TestCase):
    def setUp(self) -> None:
        self.updater = load_updater()

    def test_find_latest_magika_ignores_prerelease_and_major_bump(self) -> None:
        releases = [
            {"tag_name": "cli/v2.0.0", "draft": False, "prerelease": False},
            {"tag_name": "cli/v1.9.0-rc1", "draft": False, "prerelease": True},
            {"tag_name": "cli/v1.0.2", "draft": False, "prerelease": False},
            {"tag_name": "cli/v1.1.0", "draft": False, "prerelease": False},
        ]
        self.assertEqual(self.updater.find_latest_magika_in_major(1, releases), "v1.1.0")

    def test_main_updates_php_magika_composer_and_changelog(self) -> None:
        with tempfile.TemporaryDirectory() as tmp:
            tmp_root = Path(tmp)
            (tmp_root / ".github/workflows").mkdir(parents=True)
            shutil.copy2(ROOT / "Dockerfile", tmp_root / "Dockerfile")
            shutil.copy2(ROOT / ".github/workflows/ci.yml", tmp_root / ".github/workflows/ci.yml")
            shutil.copy2(ROOT / "package.json", tmp_root / "package.json")
            shutil.copy2(ROOT / "composer.json", tmp_root / "composer.json")
            shutil.copy2(ROOT / "CHANGELOG.md", tmp_root / "CHANGELOG.md")

            def fake_fetch(url: str, timeout: int = 30):
                if "php.net" in url:
                    return {"version": "8.5.99"}
                return [{"tag_name": "cli/v1.9.0", "draft": False, "prerelease": False}]

            calls = []

            def fake_run(cmd, cwd=None, env=None, check=False, capture_output=False, text=False, timeout=120):
                calls.append(cmd)
                if cmd[:2] == ["composer", "outdated"]:
                    out = json.dumps({
                        "installed": [
                            {"name": "aws/aws-sdk-php", "version": "3.336.0", "latest": "3.340.0", "latest-status": "semver-safe-update"},
                            {"name": "upyun/sdk", "version": "3.5.0", "latest": "4.0.0", "latest-status": "update-possible"},
                        ]
                    })
                    return mock.Mock(returncode=0, stdout=out)
                return mock.Mock(returncode=0, stdout="")

            with (
                mock.patch.object(self.updater, "ROOT", tmp_root),
                mock.patch.object(self.updater, "DOCKERFILE", tmp_root / "Dockerfile"),
                mock.patch.object(self.updater, "CI_YML", tmp_root / ".github/workflows/ci.yml"),
                mock.patch.object(self.updater, "PACKAGE", tmp_root / "package.json"),
                mock.patch.object(self.updater, "COMPOSER", tmp_root / "composer.json"),
                mock.patch.object(self.updater, "CHANGELOG", tmp_root / "CHANGELOG.md"),
                mock.patch.object(self.updater, "fetch_json", side_effect=fake_fetch),
                mock.patch.object(self.updater, "docker_tag_exists", return_value=True),
                mock.patch.object(self.updater.subprocess, "run", side_effect=fake_run),
            ):
                self.updater.os.environ.pop("GITHUB_OUTPUT", None)
                self.updater.os.environ.pop("GITHUB_STEP_SUMMARY", None)
                self.updater.main()

            self.assertIn("FROM php:8.5.99-apache", (tmp_root / "Dockerfile").read_text(encoding="utf-8"))
            self.assertIn("cli/v1.9.0/magika-installer.sh", (tmp_root / "Dockerfile").read_text(encoding="utf-8"))
            ci_text = (tmp_root / ".github/workflows/ci.yml").read_text(encoding="utf-8")
            self.assertIn("php-version: '8.5.99'", ci_text)
            self.assertIn("cli/v1.9.0/magika-installer.sh", ci_text)
            self.assertIn(["composer", "update", "--no-interaction", "--no-progress"], calls)
            changelog = (tmp_root / "CHANGELOG.md").read_text(encoding="utf-8")
            self.assertIn("8.5.99", changelog)
            self.assertIn("aws/aws-sdk-php", changelog)


if __name__ == "__main__":
    unittest.main()
