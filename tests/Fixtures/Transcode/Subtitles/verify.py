#!/usr/bin/env python3
"""Verify decoded subtitle masks, timing, attachment use and fixture metadata."""
import argparse
import hashlib
import json
from pathlib import Path
import subprocess

WIDTH, HEIGHT = 640, 360

def frame(media, filter_graph, second):
    result = subprocess.run(['ffmpeg', '-v', 'error', '-i', str(media),
        '-filter_complex', filter_graph, '-ss', str(second), '-frames:v', '1',
        '-f', 'rawvideo', '-pix_fmt', 'rgb24', '-'], check=True, capture_output=True)
    if result.stderr:
        raise AssertionError(result.stderr.decode())
    assert len(result.stdout) == WIDTH*HEIGHT*3, 'Missing decoded video frame'
    return result.stdout

def mask(data, color):
    def matches(rgb):
        red, green, blue = rgb
        return {'white': red > 180 and green > 180 and blue > 180,
            'yellow': red > 180 and green > 180 and blue < 100,
            'green': red < 100 and green > 180 and blue < 100,
            'cyan': red < 100 and green > 180 and blue > 180}[color]
    return {(x,y) for y in range(HEIGHT) for x in range(WIDTH)
        if matches(data[(y*WIDTH+x)*3:(y*WIDTH+x)*3+3])}

def expected(widths, band):
    return {(x,y) for i,width in enumerate(widths)
        for y in range(54+i*band,54+(i+1)*band) for x in range(64,64+width)}

def similarity(actual, target):
    return len(actual & target) / max(1,len(actual | target))

def main():
    parser = argparse.ArgumentParser()
    parser.add_argument('directory', type=Path, nargs='?', default=Path(__file__).parent/'media')
    args = parser.parse_args()
    root = args.directory.resolve()
    media = root/'qualification.mkv'
    inventory = json.loads((root/'inventory.json').read_text())
    for name, details in inventory['files'].items():
        assert hashlib.sha256((root/name).read_bytes()).hexdigest() == details['sha256'], name
    native_packets = json.loads(subprocess.check_output(['ffprobe', '-v', 'error',
        '-select_streams', '2', '-show_packets', '-of', 'json', str(media)]))['packets']
    assert [(float(p['pts_time']), float(p['duration_time'])) for p in native_packets] == [(1,2),(5,2)]
    assert inventory['files']['qualification.mp4']['probe']['streams'][2]['codec_name'] == 'mov_text'
    streams = inventory['files']['qualification.mkv']['probe']['streams']
    assert [stream['codec_name'] for stream in streams] == [
        'h264','aac','subrip','ass','ass','webvtt','hdmv_pgs_subtitle','dvd_subtitle','ttf']
    results = []
    for name, graph, color, target in [
        ('PGS', '[0:v][0:s:4]overlay', 'white', expected([32,64,96],16)),
        ('VobSub', '[0:v][0:s:5]overlay', 'cyan', expected([32,64,96],16)),
        ('ASS', f'subtitles={media}:si=1', 'yellow', expected([18,36,54],16)),
        ('SSA', f'subtitles={media}:si=2', 'green', expected([18,36,54],16)),
    ]:
        for second in [0.5,1.5,2.5,3.5,4.5,5.5,6.5,7.5]:
            actual = mask(frame(media,graph,second),color)
            visible = 1 <= second < 3 or 5 <= second < 7
            if visible:
                assert similarity(actual,target) > 0.90, (name,second,len(actual),similarity(actual,target))
            else:
                assert not actual, (name,second,'Cue did not clear')
        results.append({'format':name,'samples':8,'maskTolerance':'intersection/union > 0.90'})
    target = expected([18,36,54],16)
    missing_font = mask(frame(media,f"subtitles={root/'qualification.en.sdh.ass'}",1.5),'yellow')
    assert similarity(missing_font,target) < 0.5, 'Missing-font negative control unexpectedly passed'
    wrong_track = mask(frame(media,f'subtitles={media}:si=0',1.5),'yellow')
    assert similarity(wrong_track,target) < 0.5, 'Wrong-track negative control unexpectedly passed'
    print(json.dumps({'checks':results,'nativeCueWindows':[[1,3],[5,7]],'mp4Codec':'mov_text','negativeControls':['attachment omitted','wrong track'],
        'ffmpeg':subprocess.check_output(['ffmpeg','-version'],text=True).splitlines()[0]},indent=2))

if __name__ == '__main__':
    main()
