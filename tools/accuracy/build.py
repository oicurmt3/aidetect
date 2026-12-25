"""Rebuild the labelled test texts in tests/corpus/texts.jsonl.

Needs pyarrow, and the GitHub CLI for the README files. The texts are
copyrighted, so tests/corpus/ is ignored by git: do not commit or publish it.

    python tools/accuracy/build.py

Downloads are about 400 MB and are kept in tests/corpus/downloads/. Two small
sets cannot be downloaded again: research abstracts from the RAID sample, and
articles written by DeepSeek for this app. If texts.jsonl already has them,
they are kept.
"""
import base64, collections, json, os, random, re, subprocess, urllib.request
import pyarrow.parquet as pq

ROOT = os.path.join(os.path.dirname(os.path.abspath(__file__)), "..", "..")
CORPUS = os.path.join(ROOT, "tests", "corpus")
CACHE = os.path.join(CORPUS, "downloads")
OUTPUT = os.path.join(CORPUS, "texts.jsonl")
HAPE = "https://huggingface.co/datasets/browndw/human-ai-parallel-corpus/resolve/main/text_data/hape-text_%s.parquet"
ESSAYS = "https://raw.githubusercontent.com/Weixin-Liang/ChatGPT-Detector-Bias/main/Data_and_Results/%s/%s/data.json"
HC3 = "https://huggingface.co/datasets/Hello-SimpleAI/HC3/resolve/main/all.jsonl"
MODELS = {"human": "human-chunk-2", "gpt-4o": "gpt-4o-2024-08-06", "gpt-4o-mini": "gpt-4o-mini-2024-07-18", "llama-3-70b": "llama-3-70B-Instruct"}
ESSAY_SETS = [
    ("Human_Data", "TOEFL_real_91", "toefl_human", "human"),
    ("Human_Data", "HewlettStudentEssay_real_88", "school_essay_human", "human"),
    ("Human_Data", "CollegeEssay_real_70", "college_essay_human", "human"),
    ("Human_Data", "CS224N_real_145", "cs_abstract_human", "human"),
    ("GPT_Data", "CollegeEssay_gpt3PromptEng_31", "college_essay_ai", "gpt-3.5"),
    ("GPT_Data", "CollegeEssay_gpt3_31", "college_essay_ai", "gpt-3.5"),
    ("GPT_Data", "CS224N_gpt3PromptEng_145", "cs_abstract_ai", "gpt-3.5"),
    ("GPT_Data", "CS224N_gpt3_145", "cs_abstract_ai", "gpt-3.5"),
]
# README files as they were on 1 June 2021, before AI writing was common.
READMES = """torvalds/linux facebook/react vuejs/vue twbs/bootstrap django/django pallets/flask psf/requests rails/rails
laravel/laravel jquery/jquery expressjs/express redis/redis git/git nginx/nginx curl/curl numpy/numpy pandas-dev/pandas
scikit-learn/scikit-learn ansible/ansible homebrew/brew junegunn/fzf BurntSushi/ripgrep jwasham/coding-interview-university
getify/You-Dont-Know-JS mbostock/d3 mrdoob/three.js FortAwesome/Font-Awesome webpack/webpack babel/babel moment/moment
lodash/lodash hakimel/reveal.js ohmyzsh/ohmyzsh tmux/tmux neovim/neovim sharkdp/bat jgm/pandoc Leaflet/Leaflet
chartjs/Chart.js composer/composer PHPMailer/PHPMailer erusev/parsedown serverless/serverless prettier/prettier""".split()


def fetch(url, name):
    path = os.path.join(CACHE, name)
    if not os.path.exists(path):
        print("downloading", name)
        urllib.request.urlretrieve(url, path + ".part")
        os.replace(path + ".part", path)
    return path


def hape(name):
    table = pq.read_table(fetch(HAPE % name, name + ".parquet")).to_pydict()
    return {i.split("@")[0]: text for i, text in zip(table["doc_id"], table["text"])}


def mixed_texts():
    """The same 1,500 openings continued by a person and by three AI models."""
    random.seed(20261225)
    texts = {source: hape(name) for source, name in MODELS.items()}
    ids = set.intersection(*[set(t) for t in texts.values()])
    genres = collections.defaultdict(list)
    for i in sorted(ids):
        if all(150 <= len(texts[s][i].split()) <= 1200 for s in texts):
            genres[i.split("_")[0]].append(i)
    return [dict(id=i, genre=genre, source=s, text=texts[s][i], set="mixed", L=500)
            for genre, members in genres.items()
            for i in random.sample(members, min(250, len(members))) for s in texts]


def cut(text, words):
    """Whole sentences up to about this many words."""
    out = ""
    for sentence in re.split(r"(?<=[.!?])\s+", text):
        out += (" " if out else "") + sentence
        if len(out.split()) >= words:
            break
    return out


def length_texts(mixed):
    random.seed(7)
    chosen = set(random.sample(sorted({t["id"] for t in mixed}), 500))
    openings = hape("human-chunk-1")
    pool = collections.defaultdict(list)
    for t in mixed:
        pool[t["source"], t["genre"]].append(t["text"])
    out = []
    for t in mixed:
        if t["id"] not in chosen or t["source"] not in ("human", "gpt-4o"):
            continue
        add = lambda n, text: out.append(dict(id=t["id"], source=t["source"], genre=t["genre"], L=n, text=text, set="length"))
        for n in (50, 100, 200, 400):
            add(n, cut(t["text"], n))
        if t["source"] == "human":
            add(1000, openings[t["id"]] + " " + t["text"])
        add(2000, "\n\n".join(random.sample(pool[t["source"], t["genre"]], 4)))
    return out


def other_texts():
    random.seed(11)
    out = []
    for folder, name, group, source in ESSAY_SETS:
        for i, row in enumerate(json.load(open(fetch(ESSAYS % (folder, name), name + ".json"), encoding="utf8"))):
            text = row["document"].strip()
            if len(text.split()) >= 60:
                out.append(dict(id=f"{name}_{i}", set=group, genre=group.rsplit("_", 1)[0], source=source, text=text, L=0))
    answers = collections.defaultdict(list)
    for i, line in enumerate(open(fetch(HC3, "hc3.jsonl"), encoding="utf8")):
        row = json.loads(line)
        usable = lambda values: [a for a in values if 100 <= len(a.split()) <= 900]
        people, ai = usable(row["human_answers"]), usable(row["chatgpt_answers"])
        if people and ai:
            answers[row["source"]].append((i, people[0], ai[0]))
    for topic, rows in answers.items():
        for i, person, ai in random.sample(rows, min(80, len(rows))):
            out.append(dict(id=f"hc3_{i}", set="webqa_human", genre=topic, source="human", text=tidy(person), L=0))
            out.append(dict(id=f"hc3_{i}", set="webqa_ai", genre=topic, source="chatgpt", text=tidy(ai), L=0))
    return out


def tidy(text):
    """Undo the spaces HC3 puts around punctuation."""
    text = re.sub(r"([(\[])\s+", r"\1", text)
    text = re.sub(r"\s+([,.;:!?)\]])", r"\1", text)
    return re.sub(r"\s+(n't|'s|'re|'ve|'ll|'d|'m)\b", r"\1", text)


def readme_texts():
    path = os.path.join(CACHE, "readmes.json")
    if not os.path.exists(path):
        out = []
        api = lambda url: json.loads(subprocess.run(["gh", "api", url], capture_output=True, text=True, encoding="utf8").stdout)
        for repo in READMES:
            try:
                commit = api(f"repos/{repo}/commits?until=2021-06-01T00:00:00Z&path=README.md&per_page=1")[0]["sha"]
                text = base64.b64decode(api(f"repos/{repo}/contents/README.md?ref={commit}")["content"]).decode("utf8", "replace")
            except (LookupError, TypeError, ValueError):
                print("no README.md found for", repo)
                continue
            if len(text.split()) >= 80:
                out.append(dict(id="md_" + repo, set="readme_human", genre="markdown", source="human", text=" ".join(text.split(" ")[:1500]), L=0))
        json.dump(out, open(path, "w", encoding="utf8"))
    return json.load(open(path, encoding="utf8"))


if __name__ == "__main__":
    os.makedirs(CACHE, exist_ok=True)
    kept = []
    if os.path.exists(OUTPUT):
        rows = [json.loads(line) for line in open(OUTPUT, encoding="utf8")]
        kept = [r for r in rows if r["set"].startswith(("raid_", "deepseek_"))]
    mixed = mixed_texts()
    texts = mixed + length_texts(mixed) + other_texts() + readme_texts() + kept
    with open(OUTPUT + ".part", "w", encoding="utf8", newline="\n") as f:
        for t in texts:
            f.write(json.dumps(t, ensure_ascii=False) + "\n")
    os.replace(OUTPUT + ".part", OUTPUT)
    print(len(texts), "texts:", dict(collections.Counter(t["set"] for t in texts)))
