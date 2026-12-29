"""What the picker makes of the lists it gets: searching without accents, tones, styles and the catalogue. No page, no server.  python tests/run.py emoji_data"""
import json
import os
import shutil
import subprocess
import tempfile

from _lib import ROOT, check, finish, skip

if shutil.which("node") is None:
    skip("the picker's data", "no node here")
    finish()
SCRIPT = r"""
globalThis.window = globalThis;
require(process.argv[2]);
const { fold, prepUnicode, prepFa, prepCatalog, faLabel, FA_TOKEN } = EmojiData, out = {};
out.fold = [fold('Żółty  ŁOŚ!'), fold('Crème-brûlée'), fold(null)];
const uni = prepUnicode({ groups: ['smileys', 'people'], e: [[0, '😀', 'grin', 'happy'], [1, '👍', 'thumbs up', 'ok', ['👍🏻', '👍🏼', '👍🏽', '👍🏾', '👍🏿']], 'broken', [1]] });
out.uni = [uni.rows.length, uni.groups.smileys.length, uni.groups.people[0].c, uni.byChar['👍🏽'].tone, uni.byChar['👍🏽'].row.n, uni.byChar['😀'].tone];
out.nothing = [prepUnicode(null), prepUnicode({ groups: [], e: [] }), prepFa({ success: false }), prepFa({ success: true, mode: 'off', faces: [{}], styles: {} })];
const styles = { solid: { label: 'Solid' }, regular: { label: 'Regular' }, light: { label: 'Light' } };
const fa = prepFa({ success: true, mode: 'on', styles, style: 'light', classic: 'solid', scope: 'all', pages: ['faces'], faces: [{ n: 'face-grin', l: 'Grin', v: ['solid', 'gone'] }, { n: 'face-lost', v: ['gone'] }, { n: 'face-meh', v: ['regular'] }],
    catalog: { v: '7', n: 2, cats: [['animals', 'Animals', ['cat', 'dog', 'fish', 'bird']], ['x']] } });
out.fa = [Object.keys(fa.byName), fa.byName['face-grin'].v, fa.scope, fa.catalog.icons.animals.length, fa.catalog.names.x];
out.faces = prepFa({ success: true, mode: 'on', styles, scope: 'all', faces: [{ n: 'face-grin', v: ['solid'] }] }).scope;
const cat = prepCatalog({ sets: [['solid', 'regular'], ['solid', 'light'], []], cats: ['animals'], icons: [['cat', '', 'kitty', [0], 0], ['dog', 'Hound', '', [0, 9], 1], ['none', '', '', [0], 2]] }, fa);
out.cat = [cat.icons.map((i) => i.n), cat.byName.cat.v, cat.byName.dog.v, cat.byName.cat.l, cat.byName.dog.l, cat.byCat[0].length];
out.label = faLabel('face-grin-beam');
out.token = [':fa-cat:', ':fa-cat/solid:', ':fa-Cat:', ':fa-:', 'x :fa-cat:', ':fa-cat/:'].map((x) => FA_TOKEN.test(x));
process.stdout.write(JSON.stringify(out));
"""
with tempfile.NamedTemporaryFile("w", suffix=".js", delete=False, encoding="utf-8") as f:
    f.write(SCRIPT)
done = subprocess.run(["node", f.name, os.path.join(ROOT, "assets", "js", "emoji-data.js")], capture_output=True, text=True, encoding="utf-8")
os.unlink(f.name)
got = json.loads(done.stdout) if done.returncode == 0 else {}
check("the script reads its lists", done.returncode == 0, done.stderr[-600:])
check("a word is found without its accents, marks and capitals", got.get("fold") == ["zolty los", "creme brulee", ""], got.get("fold"))
check("every emoji is in its group, and each tone leads to the one it is a tone of", got.get("uni") == [2, 1, "👍", 3, "thumbs up", 0], got.get("uni"))
check("an answer that is not a list is no list", got.get("nothing") == [None] * 4, got.get("nothing"))
check("a face keeps the styles the package has, and one without any is left out", got.get("fa") == [["face-grin", "face-meh"], ["solid"], "all", 3, "x"], got.get("fa"))
check("without a catalogue there are only faces", got.get("faces") == "faces", got.get("faces"))
check("an icon begins with the site's style, or the classic one where it has not that", got.get("cat") == [["cat", "dog"], ["solid", "regular"], ["light", "solid"], "Cat", "Hound", 2], got.get("cat"))
check("the name of an icon is made of its words", got.get("label") == "Face Grin Beam", got.get("label"))
check("what counts as an icon in a text", got.get("token") == [True, True, False, False, False, False], got.get("token"))
finish()
