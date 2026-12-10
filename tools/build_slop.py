# Parse the raw wikitext of User:Guy_Macon/AI_Slop_Detection into JSON.
# Usage: python tools/build_slop.py path\to\aislop-raw.txt
import json, re, os, sys

SRC = sys.argv[1] if len(sys.argv) > 1 else r"C:\Users\pjeaj\AppData\Local\Temp\aislop-raw.txt"
if not os.path.exists(SRC):
    raise SystemExit("Pass the raw wikitext file as the first argument.")
lines = open(SRC, encoding="utf-8").read().splitlines()

def clean(s):
    s = s.strip()
    s = re.sub(r"\[\[(?:[^|\]]*\|)?([^\]]*)\]\]", r"\1", s)
    s = s.replace("'''", "").replace("''", "")
    s = s.replace("&nbsp;", " ").replace("&amp;", "&")
    s = re.sub(r"<[^>]+>", "", s)
    return re.sub(r"\s+", " ", s).strip()

items = []
cur = None
extra = []
for raw in lines:
    line = raw.rstrip()
    m = re.match(r"^\*?\s*'''\s*([A-Z]-\d{2})\s+(.*?)\s*(?:''')?\s*$", line)
    if m:
        if cur:
            items.append(cur)
        cur = {"id": m.group(1), "title": clean(m.group(2)), "description": "", "bad": "", "better": ""}
        continue
    if cur is None:
        continue
    stripped = line.strip()
    if stripped.startswith("==="):
        continue
    if stripped.startswith("::Bad:"):
        cur["bad"] = clean(stripped[len("::Bad:"):])
    elif stripped.startswith("::Better:"):
        cur["better"] = clean(stripped[len("::Better:"):])
    elif stripped.startswith(":") and not stripped.startswith("::"):
        text = clean(stripped[1:])
        if text:
            cur["description"] = (cur["description"] + " " + text).strip()
    elif stripped and not stripped.startswith("[[") and not stripped.startswith("{{"):
        # continuation of a description wrapped over lines
        if cur["bad"] or cur["better"]:
            extra.append((cur["id"], stripped))
        else:
            cur["description"] = (cur["description"] + " " + clean(stripped)).strip()
if cur:
    items.append(cur)

groups = {}
for it in items:
    groups.setdefault(it["id"][0], []).append(it)

group_names = {
    "V": "vocabulary",
    "P": "stock-phrases",
    "S": "sentence-patterns",
    "R": "structure",
    "M": "imagery",
    "C": "substance",
    "F": "formatting",
    "B": "chatbot-residue",
    "L": "social-media",
}
for it in items:
    it["group"] = group_names[it["id"][0]]

print("items", len(items))
for k, v in groups.items():
    print(k, len(v), v[0]["id"], v[-1]["id"])
print("missing desc", [i["id"] for i in items if not i["description"]])
print("missing bad", [i["id"] for i in items if not i["bad"]])
print("missing better", [i["id"] for i in items if not i["better"]])
print("extra lines", extra[:5])

for it in items[:5]:
    print(it)
for it in items[-3:]:
    print(it)

out = os.path.join(os.path.dirname(__file__), "..", "inc", "data", "ai_slop.json")
with open(out, "w", encoding="utf-8") as fh:
    json.dump(items, fh, ensure_ascii=False, indent=2)
print("wrote", os.path.abspath(out))

