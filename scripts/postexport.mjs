// Make the web export path-relative so it runs from any sub-folder (Liara static host, previews).
import fs from 'fs'; import path from 'path';
const dist = 'dist';
const js = fs.readdirSync(path.join(dist, '_expo/static/js/web')).map((f) => path.join(dist, '_expo/static/js/web', f));
for (const f of js) {
  let s = fs.readFileSync(f, 'utf8');
  s = s.split('"/assets/node_modules/').join('"./assets/nm/').split('"/assets/').join('"./assets/');
  fs.writeFileSync(f, s);
}
if (fs.existsSync(path.join(dist, 'assets/node_modules'))) fs.renameSync(path.join(dist, 'assets/node_modules'), path.join(dist, 'assets/nm'));
let html = fs.readFileSync(path.join(dist, 'index.html'), 'utf8');
html = html.split('src="/_expo/').join('src="./static/').split('href="/favicon.ico"').join('href="./favicon.ico"');
fs.writeFileSync(path.join(dist, 'index.html'), html);
// '_' folders are reserved on some static hosts/previews
fs.renameSync(path.join(dist, '_expo'), path.join(dist, 'static'));
console.log('relative paths ok');
