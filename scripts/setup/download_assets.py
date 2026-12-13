#!/usr/bin/env python3
"""Descarrega os assets do jogo do CDN oficial para a pasta local servida pelo proxy /cdn/.

Origem da lista: server-laravel/data/initEnvironment.json (a resposta capturada que o
servidor local devolve ao cliente 257):
  - extendedConfig.assetVersions  -> caminho relativo a assets/ + versão (query string)
  - textures[].hashes             -> texturas da UI (assets/textures/<hash>.<ext>)
e, do próprio cliente (HeroZero.min.js), os sons (assets/sounds/) e o
html5/basis_transcoder.wasm, que o cliente pede pelo nome.

Destino: server-laravel/public/assets/<caminho> (o mesmo que a rota /cdn/ procura).
A pasta assets/data na raiz (lida directamente por vários sistemas do servidor) passa a
ser a pasta real e public/assets/data fica como symlink relativo para ela, para
funcionar no host e dentro do contentor (que monta o projecto em /workspace).

É retomável: ficheiros já existentes não voltam a ser descarregados (use --force).
Os ficheiros que o CDN já não tem ficam listados em public/assets/_missing.txt.

Uso:
  python3 scripts/setup/download_assets.py                 # tudo (~15 500 ficheiros)
  python3 scripts/setup/download_assets.py --only data i18n textures spine
  python3 scripts/setup/download_assets.py --locales pt_BR en_GB
  python3 scripts/setup/download_assets.py --dry-run       # só mostra o plano
  python3 scripts/setup/download_assets.py --only textures --texture-fallback pl1
      # ui.atlas/ui.ktx2 da captura já não existem no CDN: grava a versão actual
      # (do mundo oficial pl1) com o nome do hash que o cliente 257 pede
  python3 scripts/setup/download_assets.py --check
      # só verifica (sem rede): 0 = completo, 1 = faltam assets não essenciais,
      # 2 = faltam essenciais (constantes, texturas da UI ou o symlink public/assets/data)
"""
from __future__ import annotations

import argparse
import json
import os
import sys
import threading
import time
import urllib.error
import urllib.parse
import urllib.request
from collections import Counter
from concurrent.futures import ThreadPoolExecutor, as_completed
from pathlib import Path

ROOT = Path(__file__).resolve().parents[2]
FIXTURE = ROOT / "server-laravel" / "data" / "initEnvironment.json"
PUBLIC_ASSETS = ROOT / "server-laravel" / "public" / "assets"
ROOT_DATA = ROOT / "assets" / "data"
# akamaized.net é o CDN que o projecto sempre usou (estado mais próximo do cliente 257);
# hz-static-2.herozerogame.com é o CDN actual do jogo oficial e serve de alternativa.
CDNS = ("https://hz-static-2.akamaized.net/assets/", "https://hz-static-2.herozerogame.com/assets/")
CDN = CDNS[0]
UA = "Mozilla/5.0 (X11; Linux x86_64) HeroZeroLocalMirror"


def load_manifest() -> dict[str, str]:
    """Devolve {caminho relativo a assets/: versão}."""
    raw = json.loads(FIXTURE.read_text(encoding="utf-8"))
    data = raw.get("data", raw)
    files: dict[str, str] = dict(data["extendedConfig"].get("assetVersions", {}))
    for tex in data.get("textures", []):
        for name, info in tex.get("hashes", {}).items():
            ext = name[name.rfind("."):]
            files.setdefault(f"textures/{info['hash']}{ext}", "")
    return files


CLIENT_JS = ROOT / "server-laravel" / "public" / "js" / "HeroZero.min.js"


def client_extras() -> tuple[dict[str, str], set[str]]:
    """Ficheiros que o cliente pede pelo nome e que não constam do assetVersions.

    - html5/basis_transcoder.wasm: descodificador das texturas .ktx2;
    - sounds/: literais "*.mp3" do HeroZero.min.js (excepto sufixos como a+"hit1.mp3")
      e os nomes compostos em runtime
      (vozes/ataques de combate com índice 1..6, banda sonora por localização).
    Os nomes compostos são candidatos: os que o CDN não tiver (404) são ignorados
    em silêncio e não vão para _missing.txt.
    """
    import re

    js = CLIENT_JS.read_text(encoding="utf-8")
    files = {"html5/basis_transcoder.wasm": ""}
    for n in set(re.findall(r'(?<!\+)"([A-Za-z0-9_\-]+\.mp3)"', js)):
        files[f"sounds/{n}"] = ""
    optional: set[str] = set()

    def cand(name: str) -> None:
        path = f"sounds/{name}.mp3"
        if path not in files:
            files[path] = ""
            optional.add(path)

    idx = [""] + [str(i) for i in range(1, 8)]
    for voice in ("voice_male_", "voice_female_", "voice_kid_"):
        for ev in ("hit", "critical", "dodge"):
            for i in idx:
                cand(f"{voice}{ev}{i}")
    for ev in ("attack", "punch", "punch_missile"):
        for i in idx:
            cand(f"battle_{ev}{i}")
    cand("battle_heal")
    for who in ("attacker", "defender", "wall"):
        for ev in ("attack", "attack_critical", "hit", "critical", "dodge"):
            cand(f"hideout_battle_{who}_{ev}")
    for i in range(0, 31):
        cand(f"soundtrack_location{i}")
    return files, optional


def ensure_data_layout() -> None:
    """assets/data (raiz) real + public/assets/data -> symlink relativo."""
    ROOT_DATA.mkdir(parents=True, exist_ok=True)
    PUBLIC_ASSETS.mkdir(parents=True, exist_ok=True)
    link = PUBLIC_ASSETS / "data"
    target = os.path.relpath(ROOT_DATA, PUBLIC_ASSETS)
    if link.is_symlink():
        if os.readlink(link) != target:
            link.unlink()
            link.symlink_to(target)
    elif link.exists():
        # pasta real deixada por uma versão anterior: move o conteúdo para a raiz
        for f in link.iterdir():
            dest = ROOT_DATA / f.name
            if not dest.exists():
                f.rename(dest)
        try:
            link.rmdir()
            link.symlink_to(target)
        except OSError:
            print(f"aviso: {link} não está vazia; deixada como pasta real", file=sys.stderr)
    else:
        link.symlink_to(target)


def local_path(rel: str) -> Path:
    if rel.startswith("data/"):
        return ROOT_DATA / rel[len("data/"):]
    return PUBLIC_ASSETS / rel


def fetch(rel: str, version: str, force: bool, retries: int = 3) -> tuple[str, str, int]:
    dest = local_path(rel)
    if dest.exists() and dest.stat().st_size > 0 and not force:
        return rel, "skip", 0
    last = ""
    for i, base in enumerate(CDNS):
        url = base + urllib.parse.quote(rel) + (f"?{version}" if version else "")
        for attempt in range(retries):
            try:
                req = urllib.request.Request(url, headers={"User-Agent": UA})
                with urllib.request.urlopen(req, timeout=60) as r:
                    body = r.read()
                dest.parent.mkdir(parents=True, exist_ok=True)
                tmp = dest.with_name(dest.name + ".part")
                tmp.write_bytes(body)
                tmp.replace(dest)
                return rel, ("ok" if i == 0 else "ok_cdn_novo"), len(body)
            except urllib.error.HTTPError as e:
                last = f"http{e.code}"
                if e.code in (403, 404):
                    break  # tenta o CDN seguinte
            except Exception as e:  # rede / timeout
                last = type(e).__name__
            time.sleep(1.5 * (attempt + 1))
    return rel, (last if last.startswith("http4") else f"erro:{last}"), 0


def texture_fallback(world: str, force: bool) -> None:
    """Texturas da UI que o CDN já não tem com o hash da captura (ex.: ui.atlas/ui.ktx2).

    Pede o initEnvironment público (sem login) ao mundo oficial indicado, obtém o hash
    actual de cada textura com o mesmo nome e grava-o com o NOME DO HASH DA CAPTURA,
    que é o que o cliente 257 pede ao nosso servidor. O atlas refere a imagem pelo
    nome lógico (meta.name), não pelo hash, por isso o par atlas+ktx2 continua válido
    desde que venham os dois da mesma versão: substitui-se sempre o grupo inteiro.
    """
    import hashlib
    import urllib.parse

    raw = json.loads(FIXTURE.read_text(encoding="utf-8"))
    old = raw.get("data", raw)["textures"]
    if not force and all(local_path(f"textures/{i['hash']}{n[n.rfind('.'):]}").exists()
                         for t in old for n, i in t["hashes"].items()):
        return  # nada em falta: não contacta o servidor oficial
    action = "initEnvironment"
    body = urllib.parse.urlencode({
        "action": action, "user_id": "0", "user_session_id": "0",
        "client_version": "html5_262", "build_number": "262",
        "auth": hashlib.md5(f"{action}GN1al3510".encode()).hexdigest(),
        "rct": "1", "keep_active": "true", "device_type": "web",
    }).encode()
    req = urllib.request.Request(f"https://{world}.herozerogame.com/request.php", data=body,
                                 headers={"User-Agent": UA})
    try:
        with urllib.request.urlopen(req, timeout=60) as r:
            resp = json.loads(r.read())
    except Exception as e:
        print(f"fallback: sem resposta de {world} ({type(e).__name__})", file=sys.stderr)
        return
    if resp.get("error"):
        print(f"fallback: {world} respondeu {resp['error']}", file=sys.stderr)
        return
    current = {t["resolution"]: t["hashes"] for t in resp["data"]["textures"]}

    for tex in old:
        res, hashes = tex["resolution"], tex["hashes"]
        groups: dict[str, list[str]] = {}
        for name in hashes:
            groups.setdefault(name.rsplit(".", 1)[0], []).append(name)
        for base, names in sorted(groups.items()):
            paths = {n: local_path(f"textures/{hashes[n]['hash']}{n[n.rfind('.'):]}") for n in names}
            if not force and all(p.exists() for p in paths.values()):
                continue
            if any(n not in current.get(res, {}) for n in names):
                print(f"fallback: {res} {base} não existe na versão actual", file=sys.stderr)
                continue
            for n, dest in paths.items():
                ext = n[n.rfind("."):]
                url = f"{CDNS[1]}textures/{current[res][n]['hash']}{ext}"
                try:
                    with urllib.request.urlopen(urllib.request.Request(url, headers={"User-Agent": UA}), timeout=120) as r:
                        data = r.read()
                except Exception as e:
                    print(f"fallback: {res} {n} falhou ({type(e).__name__})", file=sys.stderr)
                    break
                dest.parent.mkdir(parents=True, exist_ok=True)
                tmp = dest.with_name(dest.name + ".part")
                tmp.write_bytes(data)
                tmp.replace(dest)
                print(f"fallback: {res} {n}: {current[res][n]['hash']} -> gravado como {dest.name} ({len(data)} B)")


REPORT = PUBLIC_ASSETS / "_missing.txt"


def known_missing() -> dict[str, str]:
    """{caminho: estado} do último _missing.txt (ficheiros que o CDN não tem)."""
    if not REPORT.exists():
        return {}
    out = {}
    for line in REPORT.read_text(encoding="utf-8").splitlines():
        if "\t" in line:
            status, rel = line.split("\t", 1)
            out[rel] = status
    return out


def check(files: dict[str, str], optional: set[str]) -> int:
    """Sem rede. 0 completo, 1 faltam não essenciais, 2 faltam essenciais."""
    absent = {k for k, st in known_missing().items() if st.startswith("http4")}
    missing = [k for k in files if k not in optional and k not in absent and not local_path(k).exists()]
    link = PUBLIC_ASSETS / "data"
    essential = [k for k in missing if k.startswith(("data/", "textures/"))]
    if not link.is_symlink() or not link.exists():
        essential.append("public/assets/data (symlink)")
    print(f"assets: {len(files) - len(optional)} esperados, {len(missing)} em falta"
          f" ({len(essential)} essenciais){'; ex.: ' + ', '.join(sorted(essential or missing)[:3]) if missing or essential else ''}")
    return 2 if essential else (1 if missing else 0)


def main() -> int:
    ap = argparse.ArgumentParser(description=__doc__, formatter_class=argparse.RawDescriptionHelpFormatter)
    ap.add_argument("--only", nargs="*", help="categorias (1.º nível: items, sidekicks, i18n, textures, spine, data, ...)")
    ap.add_argument("--locales", nargs="*", help="só estes idiomas em i18n/ (ex.: pt_BR en_GB)")
    ap.add_argument("--workers", type=int, default=12)
    ap.add_argument("--force", action="store_true", help="volta a descarregar ficheiros existentes")
    ap.add_argument("--dry-run", action="store_true")
    ap.add_argument("--check", action="store_true", help="só verifica o que falta (sem rede); código de saída 0/1/2")
    ap.add_argument("--texture-fallback", metavar="MUNDO",
                    help="texturas da UI em falta: usar a versão actual do mundo oficial MUNDO (ex.: pl1); "
                         "faz 1 pedido initEnvironment público, sem login")
    args = ap.parse_args()
    if args.check:
        files = load_manifest()
        extras, optional = client_extras()
        for k, v in extras.items():
            files.setdefault(k, v)
        return check(files, optional)

    files = load_manifest()
    extras, optional = client_extras()
    for k, v in extras.items():
        files.setdefault(k, v)
    if args.only:
        files = {k: v for k, v in files.items() if k.split("/")[0] in set(args.only)}
    if args.locales:
        keep = set(args.locales)
        files = {k: v for k, v in files.items() if not k.startswith("i18n/") or k.split("/")[1] in keep}

    cats = Counter(k.split("/")[0] for k in files)
    print(f"{len(files)} ficheiros em {len(cats)} categorias -> {PUBLIC_ASSETS} (data/ -> {ROOT_DATA})")
    if args.dry_run:
        for c, n in cats.most_common():
            print(f"  {c:40} {n}")
        return 0

    ensure_data_layout()
    stats: Counter[str] = Counter()
    total_bytes = 0
    missing: list[str] = []
    lock = threading.Lock()
    done = 0
    t0 = time.time()
    with ThreadPoolExecutor(max_workers=args.workers) as pool:
        futs = [pool.submit(fetch, k, v, args.force) for k, v in sorted(files.items())]
        for fut in as_completed(futs):
            rel, status, size = fut.result()
            with lock:
                done += 1
                stats[status if not status.startswith("erro") else "erro"] += 1
                total_bytes += size
                if status not in ("ok", "ok_cdn_novo", "skip") and not (rel in optional and status == "http404"):
                    missing.append(f"{status}\t{rel}")
                if done % 500 == 0 or done == len(futs):
                    print(f"  {done}/{len(futs)}  {total_bytes / 1e6:.1f} MB  {dict(stats)}  {time.time() - t0:.0f}s", flush=True)

    if args.texture_fallback:
        # depois do download normal: só o que nenhum CDN tem com o hash da captura
        texture_fallback(args.texture_fallback, False)
        missing = [m for m in missing if not local_path(m.split("\t", 1)[1]).exists()]
    report = REPORT
    missing += [f"{st}\t{rel}" for rel, st in known_missing().items() if rel not in files]
    report.write_text("\n".join(sorted(missing)) + ("\n" if missing else ""), encoding="utf-8")
    print(f"concluído: {dict(stats)}, {total_bytes / 1e6:.1f} MB novos")
    if missing:
        print(f"{len(missing)} em falta/erro listados em {report}")
    return 0


if __name__ == "__main__":
    sys.exit(main())
