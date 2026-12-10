#!/usr/bin/env python3
"""Push Security Scan helper (static analysis only; never executes repo code).

Modes:
  scan   scan the pushed range, write security-scan-result.json + job summary
  issue  open/update the "Security scan alert: <repo>" issue for HIGH findings

Findings are redacted: file, line, rule and at most the first 4 characters.
"""
import datetime
import json
import os
import re
import subprocess
import sys
import tempfile

SELF = {".github/workflows/push-security-scan.yml", ".github/scripts/push_security_scan.py"}
ZERO = "0" * 40
EMPTY_TREE = "4b825dc642cb6eb9a060e54bf8d69288fbd2158"
RESULT = "security-scan-result.json"
OWNER_LOGIN = "ImeshaRanganaPerera"
ALERT_LABEL = "security-alert"
MAX_PER_RULE_FILE = 25
MAX_TOTAL = 400

SRC_EXT = {".js", ".mjs", ".cjs", ".jsx", ".ts", ".tsx", ".vue", ".svelte", ".py", ".php", ".rb", ".go",
           ".java", ".kt", ".cs", ".sh", ".bash", ".ps1", ".bat", ".cmd", ".vbs", ".pl", ".lua", ".rs"}
SKIP_CONTENT_EXT = {".png", ".jpg", ".jpeg", ".gif", ".webp", ".ico", ".bmp", ".pdf", ".woff", ".woff2",
                    ".ttf", ".otf", ".eot", ".zip", ".gz", ".tgz", ".mp3", ".mp4", ".mov", ".map", ".svg",
                    ".lock", ".sum", ".min.js", ".min.css"}
LOCKFILES = {"package-lock.json", "npm-shrinkwrap.json", "yarn.lock", "pnpm-lock.yaml", "composer.lock",
             "Pipfile.lock", "poetry.lock", "Gemfile.lock", "go.sum", "bun.lockb", "uv.lock"}
EXEC_EXT = {".exe", ".dll", ".bat", ".cmd", ".ps1", ".vbs", ".vbe", ".scr", ".msi", ".com", ".pif",
            ".so", ".dylib", ".node"}
EXEC_OK = {"gradlew.bat", "mvnw.cmd"}
HIDDEN_OK_NAMES = re.compile(
    r"^\.(github|gitignore|gitattributes|gitkeep|gitmodules|env\.(example|sample|template|dist)"
    r"|env\.[\w.-]*\.(example|sample|template)|eslintrc[\w.]*|eslintignore|prettierrc[\w.]*|prettierignore"
    r"|editorconfig|dockerignore|npmignore|nvmrc|node-version|python-version|ruby-version|tool-versions"
    r"|babelrc[\w.]*|browserslistrc|stylelintrc[\w.]*|stylelintignore|htaccess|vscode|husky|storybook"
    r"|circleci|devcontainer|changeset|well-known|cursor|cursorrules|mocharc[\w.]*|swcrc|lintstagedrc[\w.]*"
    r"|commitlintrc[\w.]*|nycrc[\w.]*|flake8|pylintrc|coveragerc|travis\.yml|gitlab-ci\.yml|php-cs-fixer[\w.]*"
    r"|phpunit[\w.]*|yarnrc(\.yml)?|nojekyll|dockerenv|vercelignore|firebaserc|gcloudignore|slugignore"
    r"|prettierrc|npmrc|mailmap|gitpod\.yml|codecov\.ya?ml|renovaterc[\w.]*|dependabot|gitkeep|keep)$")

DECODE_WORDS = re.compile(r"atob|Buffer\.from|fromCharCode|base64|b64|\bhex\b|unescape|decodeURI|charCodeAt|"
                          r"\bxor\b|decode|decrypt|inflate|fromhex|decompress|marshal\.loads|\\x[0-9a-fA-F]{2}|"
                          r"parseInt\([^)]*,\s*16\)", re.I)
REMOTE_WORDS = re.compile(r"\bfetch\s*\(|axios|https?\.(?:get|request)\b|\bresponse\b|\bres\.(?:data|text|body)\b|"
                          r"\.text\(\)|\.data\b|XMLHttpRequest|\bgot\s*\(|urlopen|requests\.get|file_get_contents\s*\(\s*['\"]?https?",
                          re.I)
CP_REMOTE = re.compile(r"\b(?:curl|wget)\b|\bfetch\s*\(|axios|https?\.(?:get|request)\b|\.data\b|\bresponse\b|"
                       r"\bres\.(?:text|body)\b|Invoke-WebRequest|DownloadString", re.I)
EVAL_CALL = re.compile(r"(?<![.\w])eval\s*\(|\bnew\s+Function\s*\(|(?<![.\w])Function\s*\(|\bvm\.run\w+\s*\(|"
                       r"(?<![.\w])exec\s*\(|\bassert\s*\(")
NEWFUNC = re.compile(r"\bnew\s+Function\s*\(|(?<![.\w])Function\s*\(")
EVAL_ONLY = re.compile(r"(?<![.\w])eval\s*\(|(?<![.\w])exec\s*\(")
CP_CALL = re.compile(r"(?:child_process|\bcp)\.(?:exec|execSync|spawn|spawnSync|execFile)\s*\(|"
                     r"(?<![.\w])(?:execSync|spawnSync|execFile)\s*\(|(?<![.\w])(?:exec|spawn)\s*\(\s*['\"`]|"
                     r"\bsubprocess\.\w+\(|\bos\.system\(|\bshell_exec\(|\bpassthru\(")
RE_B64 = re.compile(r"[A-Za-z0-9+/]{200,}={0,2}")
RE_HEX = re.compile(r"[A-Fa-f0-9]{200,}")
RE_XESC = re.compile(r"\\x[0-9a-fA-F]{2}")
RE_0X = re.compile(r"\b_0x[0-9a-fA-F]{4,6}\b")
RE_PAD = re.compile(r"\S[ \t]{80,}\S")

# (rule, regex, applies(path, ext) -> bool)
def _not_md(p, e): return e not in {".md", ".markdown", ".txt", ".rst"}
def _any(p, e): return True
def _src(p, e): return e in SRC_EXT
def _py(p, e): return e == ".py"
def _pkg(p, e): return os.path.basename(p) == "package.json"
def _npmrc(p, e): return os.path.basename(p) == ".npmrc"
def _vs_tasks(p, e): return p.endswith(".vscode/tasks.json")
def _vs_settings(p, e): return p.endswith(".vscode/settings.json")

LINE_RULES = [
    ("loader-npm-ws", re.compile(r"\.npm-ws"), _any),
    ("loader-c2-ip", re.compile(r"95\.135\.181\.84"), _any),
    ("loader-node-init", re.compile(r"\bnode\s+(?:\./)?init(?:\.js)?\s*(?:&&|;|\||\"|'|$)"), _not_md),
    ("loader-eth-payload", re.compile(r"ethplorer\.io|publicnode\.com|eth_getTransactionBy\w+"), _not_md),
    ("loader-py-session", re.compile(r"^\s*(?:import\s+utils\.session|from\s+utils\.session\s+import|from\s+utils\s+import\s+session)\b"), _py),
    ("loader-0x-path", re.compile(r"(?<![\w.])[/\\]0x[/\\]\w+"), _not_md),
    ("npm-lifecycle-script", re.compile(r"\"(?:preinstall|install|postinstall|prepare)\"\s*:"), _pkg),
    ("npmrc-script-shell", re.compile(r"script-shell"), _npmrc),
    ("vscode-autorun-task", re.compile(r"folderOpen"), _vs_tasks),
    ("vscode-auto-tasks-enabled", re.compile(r"allowAutomaticTasks"), _vs_settings),
    ("curl-pipe-shell", re.compile(r"\b(?:curl|wget)\b[^|\n]*\|\s*(?:sudo\s+)?(?:ba|z|da|k)?sh\b|"
                                   r"\b(?:curl|wget)\b[^|\n]*\|\s*(?:pwsh|powershell)", re.I), _not_md),
    ("powershell-encoded-or-iex", re.compile(r"-EncodedCommand\b|powershell[^\n]{0,80}\s-e(?:nc)?\s+[A-Za-z0-9+/=]{20,}|"
                                             r"\bIEX\b|Invoke-Expression", re.I), _not_md),
]

def sh(*args, check=True, text=True):
    p = subprocess.run(args, capture_output=True)
    if check and p.returncode != 0:
        raise RuntimeError("command failed: %s" % " ".join(args[:4]))
    return p.stdout.decode("utf-8", "replace") if text else p.stdout

def git_ok(*args):
    return subprocess.run(("git",) + args, capture_output=True).returncode == 0

def git(*args, check=True):
    return sh("git", "-c", "core.quotepath=off", *args, check=check)

def prev4(s):
    s = s or ""
    return s[:4]

def resolve_range():
    ev = os.environ.get("EVENT_NAME", "")
    head = os.environ.get("HEAD_SHA") or git("rev-parse", "HEAD").strip()
    default = os.environ.get("DEFAULT_BRANCH", "main")
    on_default = os.environ.get("REF_NAME", "") == default
    base = None
    if ev == "pull_request" and os.environ.get("BASE_SHA"):
        b = os.environ["BASE_SHA"]
        if git_ok("cat-file", "-e", b + "^{commit}"):
            base = git("merge-base", b, head, check=False).strip() or b
    elif ev == "push":
        b = os.environ.get("BEFORE", "")
        if b and b != ZERO and git_ok("cat-file", "-e", b + "^{commit}"):
            base = b
    if base is None:
        ref = "origin/" + default
        if git_ok("rev-parse", "--verify", "-q", ref + "^{commit}"):
            mb = git("merge-base", ref, head, check=False).strip()
            if mb and mb != head:
                base = mb  # new branch or force push: diff against default branch
            elif ev == "push" and not on_default and mb == head:
                base = head  # branch has no commits beyond the default branch
        if base is None:
            base = head + "^" if git_ok("rev-parse", "--verify", "-q", head + "^") else EMPTY_TREE
            if base.endswith("^"):
                base = git("rev-parse", base).strip()
    return base, head

def parse_diff(base, head):
    out = sh("git", "-c", "core.quotepath=off", "diff", "-U0", "--no-color", "--no-ext-diff", "--no-renames",
             "--diff-filter=ACMRTD", base, head, text=False).decode("utf-8", "replace")
    files = {}
    cur = None
    ln = 0
    for raw in out.split("\n"):
        m = re.match(r"^diff --git a/(.+) b/\1$", raw)
        if m:
            cur = files.setdefault(m.group(1), {"status": "M", "binary": False, "added": []})
            continue
        if cur is None:
            continue
        if raw.startswith("new file mode"):
            cur["status"] = "A"
        elif raw.startswith("deleted file mode"):
            cur["status"] = "D"
        elif raw.startswith("Binary files") or raw.startswith("GIT binary patch"):
            cur["binary"] = True
        elif raw.startswith("@@"):
            m = re.match(r"^@@ -\d+(?:,\d+)? \+(\d+)(?:,\d+)? @@", raw)
            ln = int(m.group(1)) if m else 0
        elif raw.startswith("+") and not raw.startswith("+++"):
            cur["added"].append((ln, raw[1:].rstrip("\r")))
            ln += 1
    return files

def show(ref, path):
    p = subprocess.run(["git", "show", "%s:%s" % (ref, path)], capture_output=True)
    return p.stdout.decode("utf-8", "replace") if p.returncode == 0 else None

def ext_of(path):
    b = os.path.basename(path).lower()
    if b.endswith(".min.js"): return ".min.js"
    if b.endswith(".min.css"): return ".min.css"
    return os.path.splitext(b)[1]

def run_gitleaks(base, head):
    exe = os.environ.get("GITLEAKS_BIN", "gitleaks")
    opts = head if base == EMPTY_TREE else "%s..%s" % (base, head)
    rp = tempfile.mktemp(suffix=".json")
    try:
        p = subprocess.run([exe, "git", ".", "--log-opts", opts, "--report-format", "json", "--report-path", rp,
                            "--exit-code", "0", "--no-banner", "--log-level", "error"],
                           capture_output=True, timeout=600)
        if p.returncode != 0:
            raise RuntimeError("gitleaks failed with exit code %d" % p.returncode)
        data = json.load(open(rp)) if os.path.exists(rp) and os.path.getsize(rp) else []
    finally:
        if os.path.exists(rp):
            os.remove(rp)  # report holds raw secrets; never keep or upload it
    res = []
    for f in data or []:
        if f.get("File") in SELF:
            continue
        res.append((f.get("RuleID", "secret"), f.get("File", ""), int(f.get("StartLine") or 0), prev4(f.get("Secret", ""))))
    return res

def dep_maps(path, base, head):
    name = os.path.basename(path)
    secs = ("require", "require-dev") if name == "composer.json" else \
        ("dependencies", "devDependencies", "optionalDependencies", "peerDependencies")
    def load(ref):
        t = show(ref, path) if ref != EMPTY_TREE else None
        if t is None:
            return {}, ""
        try:
            j = json.loads(t)
        except Exception:
            return {}, t
        d = {}
        for s in secs:
            if isinstance(j.get(s), dict):
                for k, v in j[s].items():
                    d[k] = str(v)
        return d, t
    return load(base), load(head)

def line_of(text, needle):
    for i, l in enumerate(text.split("\n"), 1):
        if '"%s"' % needle in l:
            return i
    return 0

def scan(base, head):
    findings = []
    counts = {}
    def add(sev, rule, file, line=0, preview="", detail=""):
        k = (rule, file)
        counts[k] = counts.get(k, 0) + 1
        if counts[k] > MAX_PER_RULE_FILE or len(findings) >= MAX_TOTAL:
            return
        findings.append({"severity": sev, "rule": rule, "file": file, "line": line, "preview": preview, "detail": detail})

    files = parse_diff(base, head)
    # 1. secrets
    for rule, f, l, pv in run_gitleaks(base, head):
        add("HIGH", "secret:" + rule, f, l, pv)

    for path, info in sorted(files.items()):
        st = info["status"]
        if st == "D":
            continue
        if path in SELF:
            if st == "M":
                add("MEDIUM", "scanner-self-modified", path, 0, "", "Push Security Scan file was changed; review manually")
            continue
        parts = path.split("/")
        b = parts[-1]
        ext = ext_of(path)
        # name / path based
        if ".node_modules" in parts[:-1] or b == ".node_modules":
            add("HIGH", "loader-dot-node_modules", path)
        if any(p.startswith(".npm-ws") for p in parts):
            add("HIGH", "loader-npm-ws-name", path)
        if b == "init" or b == "config.bat" or b == "fa-solid-700.ttf":
            add("HIGH", "loader-known-filename", path, 0, "", b)
        if ext in EXEC_EXT and b.lower() not in EXEC_OK and st in ("A", "M"):
            add("HIGH", "executable-or-binary-file", path, 0, "", ext)
        if st == "A" and parts[0] != ".github":
            for p in parts:
                if p.startswith(".") and not HIDDEN_OK_NAMES.match(p):
                    add("HIGH", "hidden-file-or-dir", path, 0, prev4(p))
                    break
        # medium: path based
        if path.startswith(".github/workflows/"):
            add("MEDIUM", "workflow-changed", path, 0, "", "added" if st == "A" else "modified")
        if b in LOCKFILES and not info["binary"]:
            add("MEDIUM", "lockfile-changed", path, 0, "", "%d added lines" % len(info["added"]))
            for ln, t in info["added"]:
                m = re.search(r"(?:\"resolved\":\s*\"|^\s*resolved\s+\")((?!https://registry\.(?:npmjs\.org|yarnpkg\.com)/)[^\"]{4})", t)
                if m:
                    add("MEDIUM", "lockfile-nonstandard-source", path, ln, m.group(1))
        # dependencies
        if b in ("package.json", "composer.json") and not info["binary"]:
            (old, _), (new, newtext) = dep_maps(path, base, head)
            for k, v in sorted(new.items()):
                if k not in old:
                    add("MEDIUM", "dependency-added", path, line_of(newtext, k), "", "%s@%s" % (k, v))
                elif old[k] != v:
                    add("MEDIUM", "dependency-changed", path, line_of(newtext, k), "", "%s %s -> %s" % (k, old[k], v))
        if re.match(r"^requirements[\w.-]*\.txt$", b):
            for ln, t in info["added"]:
                s = t.strip()
                if s and not s.startswith(("#", "-")):
                    add("MEDIUM", "dependency-added", path, ln, "", s[:120])
        # content based
        if info["binary"] or ext in SKIP_CONTENT_EXT or b in LOCKFILES:
            continue
        cfg = bool(re.match(r"^(\.env[\w.-]*|config\.(js|ts|json|php|py|ya?ml)|environment[\w.]*\.ts|settings\.py|appsettings[\w.]*\.json|application[\w.-]*\.(properties|ya?ml))$", b)) \
            or any(p in ("config", "configs", "environments") for p in parts[:-1])
        is_frontend_path = any(p.lower() in ("frontend", "client", "web", "public", "components", "pages", "views", "ui", "www", "static", "assets") for p in parts[:-1])
        server_boot = (not is_frontend_path) and ext in {".js", ".ts", ".mjs", ".cjs"} and \
            re.match(r"^(server|app|index|main|www|start|bootstrap|init|serve)\.", b.lower())
        frontend_file = None
        for ln, t in info["added"]:
            t = t[:200000]
            for rule, rx, ok in LINE_RULES:
                if ok(path, ext):
                    m = rx.search(t)
                    if m:
                        add("HIGH", rule, path, ln, prev4(m.group(0)))
            if ext in SRC_EXT or ext in {".html", ".json", ".yml", ".yaml"}:
                m = EVAL_ONLY.search(t)
                if m and DECODE_WORDS.search(t):
                    add("HIGH", "eval-decoded-string", path, ln, prev4(m.group(0)))
                m = NEWFUNC.search(t)
                if m and DECODE_WORDS.search(t):
                    add("HIGH", "new-function-decoded-string", path, ln, prev4(m.group(0)))
                m = EVAL_CALL.search(t)
                if m and REMOTE_WORDS.search(t) and not m.group(0).lstrip().startswith("assert"):
                    add("HIGH", "eval-remote-content", path, ln, prev4(m.group(0)))
                m = CP_CALL.search(t)
                if m and CP_REMOTE.search(t):
                    add("HIGH", "child-process-remote-content", path, ln, prev4(m.group(0)))
            if server_boot and re.search(r"require\(\s*['\"]socket\.io-client['\"]\s*\)|from\s+['\"]socket\.io-client['\"]|import\(\s*['\"]socket\.io-client['\"]", t):
                if frontend_file is None:
                    body = show(head, path) or ""
                    frontend_file = bool(re.search(r"from\s+['\"](?:react|react-dom|vue|svelte|@angular/\w+|next)['\"]|require\(['\"](?:react|vue)['\"]\)", body))
                if not frontend_file:
                    add("HIGH", "socketio-client-in-server-bootstrap", path, ln, "sock")
            if ext in SRC_EXT:
                if len(t) > 1000:
                    add("HIGH", "obfuscation-long-line", path, ln, prev4(t.lstrip()), "%d chars" % len(t))
                m = RE_HEX.search(t)
                if m and "data:" not in t[:m.start()][-30:]:
                    add("HIGH", "obfuscation-hex-blob", path, ln, prev4(m.group(0)), "%d chars" % len(m.group(0)))
                for m in RE_B64.finditer(t):
                    g = m.group(0)
                    if re.search(r"[a-z]", g) and re.search(r"[A-Z]", g) and re.search(r"\d", g) and "data:" not in t[:m.start()][-30:]:
                        add("HIGH", "obfuscation-base64-blob", path, ln, prev4(g), "%d chars" % len(g))
                        break
                if len(RE_XESC.findall(t)) >= 8:
                    add("HIGH", "obfuscation-hex-escapes", path, ln, prev4(t.lstrip()))
                if len(RE_0X.findall(t)) >= 3:
                    add("HIGH", "obfuscation-0x-identifiers", path, ln, "_0x")
                m = RE_PAD.search(t)
                if m:
                    add("HIGH", "obfuscation-padded-payload", path, ln, prev4(t.lstrip()))
            if cfg and (re.search(r"(?i)\b(?:api|base|backend|server|host|endpoint)[\w.-]*\s*[:=]\s*['\"]?https?://", t)
                        or re.search(r"\b(?:API_URL|BASE_URL|API_BASE\w*|BACKEND_URL|VITE_API\w*|REACT_APP_API\w*|NEXT_PUBLIC_API\w*|NG_APP_API\w*)\b", t)):
                add("MEDIUM", "api-base-url-config-changed", path, ln, "")
    # drop duplicate (rule,file,line)
    seen, uniq = set(), []
    for f in findings:
        k = (f["rule"], f["file"], f["line"], f["detail"])
        if k not in seen:
            seen.add(k)
            uniq.append(f)
    return uniq

def esc_data(s): return s.replace("%", "%25").replace("\r", "%0D").replace("\n", "%0A")
def esc_prop(s): return esc_data(s).replace(":", "%3A").replace(",", "%2C")
def md(s): return str(s).replace("|", "\\|").replace("`", "'").replace("\n", " ")

def write_outputs(res):
    hi = [f for f in res["findings"] if f["severity"] == "HIGH"]
    me = [f for f in res["findings"] if f["severity"] == "MEDIUM"]
    for f in (hi + me)[:50]:
        lvl = "error" if f["severity"] == "HIGH" else "warning"
        loc = "file=%s" % esc_prop(f["file"]) + (",line=%d" % f["line"] if f["line"] else "")
        msg = "%s %s%s" % (f["severity"], f["rule"], (": " + f["detail"]) if f["detail"] else "")
        print("::%s %s,title=Push Security Scan::%s" % (lvl, loc, esc_data(msg)))
    lines = ["## Push Security Scan",
             "",
             "Repo `%s` | ref `%s` | commit `%s` | pusher `%s`" % (res["repo"], res["ref"], res["sha"][:12], res["pusher"]),
             "",
             "Scanned range: `%s..%s` | **HIGH: %d** | **MEDIUM: %d**" % (res["range"]["base"][:12], res["range"]["head"][:12], len(hi), len(me)),
             ""]
    if not res["findings"]:
        lines.append("No findings in the changed files.")
    else:
        lines += ["| Severity | Rule | File | Line | First 4 chars | Detail |", "|---|---|---|---|---|---|"]
        for f in hi + me:
            lines.append("| %s | %s | `%s` | %s | `%s` | %s |" % (f["severity"], md(f["rule"]), md(f["file"]), f["line"] or "", md(f["preview"]), md(f["detail"])))
    summ = os.environ.get("GITHUB_STEP_SUMMARY")
    text = "\n".join(lines) + "\n"
    if summ:
        with open(summ, "a") as fh:
            fh.write(text)
    else:
        print(text)
    out = os.environ.get("GITHUB_OUTPUT")
    if out:
        with open(out, "a") as fh:
            fh.write("high_count=%d\nmedium_count=%d\n" % (len(hi), len(me)))

def do_scan():
    base, head = resolve_range()
    res = {"repo": os.environ.get("REPO", ""), "ref": os.environ.get("REF_NAME", ""), "sha": head,
           "pusher": os.environ.get("PUSHER", ""), "event": os.environ.get("EVENT_NAME", ""),
           "time": datetime.datetime.now(datetime.timezone.utc).strftime("%Y-%m-%dT%H:%M:%SZ"),
           "range": {"base": base, "head": head}, "run_url": os.environ.get("RUN_URL", "")}
    if base == head:
        res["findings"] = []
    else:
        res["findings"] = scan(base, head)
    res["high_count"] = sum(1 for f in res["findings"] if f["severity"] == "HIGH")
    res["medium_count"] = sum(1 for f in res["findings"] if f["severity"] == "MEDIUM")
    with open(RESULT, "w") as fh:
        json.dump(res, fh, indent=1)
    write_outputs(res)
    return 0

def gh(*args, check=False):
    return subprocess.run(["gh"] + list(args), capture_output=True, text=True)

def do_issue():
    res = json.load(open(RESULT))
    repo = os.environ.get("GITHUB_REPOSITORY") or res["repo"]
    short = repo.split("/")[-1]
    title = "Security scan alert: %s" % short
    hi = [f for f in res["findings"] if f["severity"] == "HIGH"]
    rows = ["| Rule | File | Line | First 4 chars |", "|---|---|---|---|"]
    for f in hi[:60]:
        rows.append("| %s | `%s` | %s | `%s` |" % (md(f["rule"]), md(f["file"]), f["line"] or "", md(f["preview"])))
    if len(hi) > 60:
        rows.append("| ... | %d more in the artifact | | |" % (len(hi) - 60))
    body = "\n".join([
        "@%s Push Security Scan found **%d HIGH** finding(s)." % (OWNER_LOGIN, len(hi)), "",
        "- Repo: `%s`" % repo, "- Ref: `%s`" % res["ref"],
        "- Commit: [%s](https://github.com/%s/commit/%s)" % (res["sha"][:12], repo, res["sha"]),
        "- Pusher: `%s`" % res["pusher"], "- Time: %s" % res["time"],
        "- Run: %s" % res["run_url"], "", "Findings are redacted (file, line, rule, first 4 characters only):", "",
    ] + rows + ["", "Full redacted result: `security-scan-result.json` artifact on the run (90 days).",
                "Treat any machine that ran this code as potentially compromised and rotate exposed credentials."]) + "\n"
    bf = tempfile.mktemp(suffix=".md")
    open(bf, "w").write(body)
    gh("label", "create", ALERT_LABEL, "--color", "B60205", "--description", "Automated security scan alert", "--force")
    lst = gh("issue", "list", "--label", ALERT_LABEL, "--state", "open", "--limit", "100", "--json", "number,title")
    num = None
    try:
        for i in json.loads(lst.stdout or "[]"):
            if i["title"] == title:
                num = i["number"]
                break
    except Exception:
        pass
    if num:
        gh("issue", "edit", str(num), "--body-file", bf, "--add-assignee", OWNER_LOGIN, "--add-label", ALERT_LABEL)
        c = "@%s new alert: %d HIGH finding(s) in commit `%s` by `%s` on `%s`. Run: %s" % (
            OWNER_LOGIN, len(hi), res["sha"][:12], res["pusher"], res["ref"], res["run_url"])
        r = gh("issue", "comment", str(num), "--body", c)
    else:
        r = gh("issue", "create", "--title", title, "--body-file", bf, "--label", ALERT_LABEL, "--assignee", OWNER_LOGIN)
        if r.returncode != 0:
            r = gh("issue", "create", "--title", title, "--body-file", bf, "--label", ALERT_LABEL)
    os.remove(bf)
    print("issue step exit code:", r.returncode)
    if r.returncode != 0:
        print(r.stderr[:300])
    return 0 if r.returncode == 0 else 1

if __name__ == "__main__":
    mode = sys.argv[1] if len(sys.argv) > 1 else "scan"
    sys.exit(do_scan() if mode == "scan" else do_issue())
