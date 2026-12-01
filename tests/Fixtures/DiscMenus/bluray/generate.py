#!/usr/bin/env python3
"""Author synthetic HDMV and BD-J fixtures into a new caller-owned directory."""

import argparse
import hashlib
import json
import os
from pathlib import Path
import shutil
import struct
import subprocess
import sys

SOURCE = Path(__file__).resolve().parent


def run(*args, **kwargs):
    subprocess.run([str(arg) for arg in args], check=True, **kwargs)


def absolute_path(value):
    path = Path(value)
    if not path.is_absolute():
        raise argparse.ArgumentTypeError("provide an absolute path")
    return path.resolve()


def digest(path):
    return hashlib.sha256(path.read_bytes()).hexdigest()


def generate_media(root):
    media = root / "media"
    media.mkdir()

    def ffmpeg(*args):
        run("ffmpeg", "-hide_banner", "-loglevel", "error", "-y", *args)

    for name, pattern in (("main", "testsrc2"), ("bonus", "smptebars")):
        marker = []
        if name == "main":
            marker = ["-vf", ",".join(
                f"drawbox=x=96:y=72:w=192:h=108:color={color}:t=fill:enable='{when}'"
                for color, when in (
                    ("0xff0000", "lt(t,4)"),
                    ("0x00ff00", "gte(t,4)*lt(t,8)"),
                    ("0x0000ff", "gte(t,8)"),
                )
            )]
        ffmpeg(
            "-f", "lavfi", "-i", f"{pattern}=size=1920x1080:rate=24000/1001",
            "-t", "12", *marker, "-c:v", "libx264", "-preset", "ultrafast",
            "-profile:v", "high", "-level", "4.1", "-pix_fmt", "yuv420p",
            "-x264-params", "keyint=24:min-keyint=1:bframes=0",
            "-f", "h264", media / f"{name}.264",
        )
    for language, frequency in (("deu", 440), ("eng", 660)):
        ffmpeg(
            "-f", "lavfi", "-i", f"sine=frequency={frequency}:sample_rate=48000",
            "-t", "12", "-ac", "2", "-c:a", "ac3", "-b:a", "192k",
            media / f"{language}.ac3",
        )
    (media / "eng.srt").write_text(
        "1\n00:00:01,000 --> 00:00:04,000\nORIGINAL FIXTURE SUBTITLE\n",
        encoding="utf-8",
    )
    return media


def generate_hdmv(root, media):
    from core.disc_adapter import build_export_plan
    from core.disc_edit import starter_project, add_film, add_nav_button
    from core.disc_model import Chapter, Track
    from core.menu_templates import create_chapter_menus, create_language_menus
    from modules.disc_export import export_disc
    from modules.udf250_writer import create_udf250_iso_from_tree

    graph = starter_project()
    graph.settings.project_name = "BAANDER_HD_MENU"
    graph.settings.export_format = "folder"
    graph.settings.app_lang = "en"
    graph.settings.output_path = str(root / "hdmv")
    (root / "hdmv").mkdir()
    graph.main_menu.background.duration = 10.0
    film = graph.films[0]
    film.name = "Original test pattern"
    film.video_base = str(media / "main.264")
    film.fps = 23.976
    film.audio_tracks = [
        Track(id=language, path=str(media / f"{language}.ac3"), lang=language)
        for language in ("deu", "eng")
    ]
    film.subtitle_tracks = [Track(id="eng", path=str(media / "eng.srt"), lang="eng")]
    film.chapters = [
        Chapter(id=str(index), time=time)
        for index, time in enumerate(("00:00:00.000", "00:00:04.000", "00:00:08.000"))
    ]
    bonus = add_film(graph, "Original colour bars", (720.0, 200.0))
    bonus.video_base = str(media / "bonus.264")
    bonus.fps = 23.976
    add_nav_button(graph, graph.main_menu.id, "COLOUR BARS", bonus.id)
    create_chapter_menus(graph, film.id)
    create_language_menus(graph, film.id)
    plan = build_export_plan(graph)
    ok, message = export_disc(plan.project_state, print, lambda _: None, plan.pages_specs)
    if not ok:
        raise RuntimeError(message)
    create_udf250_iso_from_tree(str(root / "hdmv"), str(root / "hdmv.iso"), volume_label="BAANDER_HD_MENU")


def validate_hdmv(root):
    from modules.bdsim.disc import load_disc
    from modules.bdsim.explore import explore, format_report
    from modules.bdsim.hdmv import PSR_PRIMARY_AUDIO, PSR_PG_STREAM
    from modules.bdsim.player import Player, STATE_FILM

    disc = load_disc(str(root / "hdmv"))
    reports = []
    for television_3d in (True, False):
        report = explore(disc, tv_3d=television_3d)
        if not report.ok or report.titles_reached != {1, 2}:
            raise RuntimeError(format_report(disc, [report]))
        reports.append(format_report(disc, [report]))
    chapter_starts = set()
    for composition in disc.compositions.values():
        for page in composition.pages:
            for button in page.buttons():
                player = Player(disc)
                player.insert_disc()
                player._select_page(page.page_id)
                player.activate_button(button.button_id)
                if player.state == STATE_FILM and player.start_mark is not None:
                    chapter_starts.add((player.playlist_id, player.start_mark))
    if chapter_starts != {(1, 0), (1, 1), (1, 2)}:
        raise RuntimeError(f"Unexpected chapter targets: {chapter_starts}")
    player = Player(disc)
    player.insert_disc()
    player._select_page(3)
    for button_id in (2, 3, 6):
        player.activate_button(button_id)
    if (player.state, player.regs.psr[PSR_PRIMARY_AUDIO], player.regs.psr[PSR_PG_STREAM]) != (STATE_FILM, 2, 0x80000001):
        raise RuntimeError("Language menu did not carry audio/subtitle selections")
    (root / "hdmv-authoring-validation.txt").write_text("\n".join(reports), encoding="utf-8")


def generate_bdj(root, cookbook, api_jar):
    from modules.udf250_writer import create_udf250_iso_from_tree

    classes = root / "bdj-classes"
    classes.mkdir()
    run("javac", "--release", "8", "-cp", api_jar, "-d", classes, SOURCE / "GunBunnyXlet.java")
    disc = root / "bdj"
    shutil.copytree(root / "hdmv", disc)
    shutil.copyfile(cookbook / "release-notes/LICENSE.html", disc / "HD-COOKBOOK-LICENSE.html")
    bdmv = disc / "BDMV"
    (bdmv / "JAR").mkdir(exist_ok=True)
    (bdmv / "BDJO").mkdir(exist_ok=True)
    run("jar", "cf", bdmv / "JAR/00000.jar", "-C", classes, ".")
    shutil.copyfile(cookbook / "DiscCreationTools/bdjo/samples/00000.bdjo", bdmv / "BDJO/00000.bdjo")
    # Interactive BD-J entries follow the Cookbook Bridgehead disc's index layout.
    entry = bytes.fromhex("800000008000") + b"00000\0"
    body = entry + entry + struct.pack(">H", 1) + entry
    app_info = struct.pack(">I", 34) + bytes(34)
    index = b"INDX0200" + struct.pack(">II", 40 + len(app_info), 0) + bytes(24)
    index += app_info + struct.pack(">I", len(body)) + body
    (bdmv / "index.bdmv").write_bytes(index)
    shutil.copyfile(bdmv / "index.bdmv", bdmv / "BACKUP/index.bdmv")
    shutil.copytree(bdmv / "BDJO", bdmv / "BACKUP/BDJO", dirs_exist_ok=True)
    create_udf250_iso_from_tree(str(disc), str(root / "bdj.iso"), volume_label="BAANDER_BDJ_INPUT")


def main():
    parser = argparse.ArgumentParser(description=__doc__)
    parser.add_argument("--scratch", required=True, type=absolute_path, help="new absolute output directory; must not exist")
    parser.add_argument("--openbdauth", required=True, type=absolute_path)
    parser.add_argument("--cookbook", required=True, type=absolute_path)
    parser.add_argument("--bdj-jar", required=True, type=absolute_path)
    parser.add_argument("--tsmuxer", required=True, type=absolute_path)
    parser.add_argument("--disc-forge", type=absolute_path, help="optional local source with its canvas dependency installed")
    args = parser.parse_args()
    if args.scratch.is_relative_to(SOURCE.parents[3]):
        parser.error("--scratch must be outside the repository")
    if args.scratch.exists():
        parser.error("--scratch must be a new directory")
    required = [
        args.openbdauth / "modules/disc_export.py",
        args.cookbook / "DiscCreationTools/bdjo/samples/00000.bdjo",
        args.cookbook / "release-notes/LICENSE.html",
        args.bdj_jar, args.tsmuxer,
    ]
    if args.disc_forge:
        required.append(args.disc_forge / "src/core/pipeline.js")
    for path in required:
        if not path.is_file():
            parser.error(f"missing local prerequisite: {path}")
    sys.dont_write_bytecode = True
    sys.path.insert(0, str(args.openbdauth))
    # OpenBDAuth discovers tsMuxeR by name; keep a caller-supplied executable local.
    args.scratch.mkdir(parents=False)
    tools = args.scratch / "tools"
    tools.mkdir()
    (tools / "tsMuxeR").symlink_to(args.tsmuxer)
    os.environ["PATH"] = str(tools) + os.pathsep + os.environ["PATH"]
    os.environ.setdefault("QT_QPA_PLATFORM", "offscreen")
    from modules.external_tools import find_tool, TSMUXER
    if Path(find_tool(TSMUXER) or "").resolve() != args.tsmuxer:
        parser.error("OpenBDAuth bundled tools override --tsmuxer; use its source archive without bundled binaries")
    media = generate_media(args.scratch)
    generate_hdmv(args.scratch, media)
    validate_hdmv(args.scratch)
    generate_bdj(args.scratch, args.cookbook, args.bdj_jar)
    if args.disc_forge:
        run("node", SOURCE / "generate-popup.cjs", args.disc_forge, args.scratch, args.tsmuxer)
        from modules.udf250_writer import create_udf250_iso_from_tree
        create_udf250_iso_from_tree(
            str(args.scratch / "popup/ORIGINAL_POPUP"), str(args.scratch / "popup.iso"),
            volume_label="ORIGINAL_POPUP",
        )
    manifest = {
        "local_inputs": {str(path): digest(path) for path in required},
        "images": {path.name: digest(path) for path in args.scratch.glob("*.iso")},
        "fixtures": ["hdmv", "bdj"] + (["popup/ORIGINAL_POPUP"] if args.disc_forge else []),
    }
    (args.scratch / "fixture-manifest.json").write_text(json.dumps(manifest, indent=2) + "\n", encoding="utf-8")
    print(f"Fixtures and authoring receipts: {args.scratch}")


if __name__ == "__main__":
    main()
