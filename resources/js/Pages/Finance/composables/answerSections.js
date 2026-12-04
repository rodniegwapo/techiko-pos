/**
 * Splits an AI answer into its parts: paragraphs and list lines ("- ", "* ", "1. "), with
 * "What to watch:" / "Suggested next steps:" starting a new headed section. The model sometimes
 * answers in Markdown, so heading marks ("## ") and bold around a section name are tolerated;
 * bold inside a line is kept for answerInline() to render.
 */
export function answerSections(text) {
    if (!text) return [];
    const out = [{ heading: null, paragraphs: [], bullets: [] }];
    for (const raw of text.split("\n")) {
        let line = raw.trim().replace(/^#{1,6}\s+/, "");
        if (!line || /^(-{3,}|\*{3,}|_{3,})$/.test(line)) continue;
        const bare = line.replace(/\*\*|__/g, "").trim();
        if (/^(what to watch|suggested next steps)\s*:?$/i.test(bare)) {
            out.push({ heading: bare.replace(/:$/, ""), paragraphs: [], bullets: [] });
            continue;
        }
        const current = out[out.length - 1];
        if (/^([-•*]|\d+[.)])\s+/.test(line)) current.bullets.push(line.replace(/^([-•*]|\d+[.)])\s+/, ""));
        else current.paragraphs.push(line);
    }
    return out.filter((s) => s.paragraphs.length || s.bullets.length);
}

/**
 * Splits one line into plain and bold runs: "**Net profit** fell" gives
 * [{ text: "Net profit", bold: true }, { text: " fell", bold: false }]. Stray marks are dropped.
 */
export function answerInline(line) {
    const parts = [];
    const re = /\*\*(.+?)\*\*|__(.+?)__/g;
    let last = 0;
    let m;
    while ((m = re.exec(line))) {
        if (m.index > last) parts.push({ text: line.slice(last, m.index), bold: false });
        parts.push({ text: m[1] ?? m[2], bold: true });
        last = re.lastIndex;
    }
    if (last < line.length) parts.push({ text: line.slice(last), bold: false });
    return parts.map((p) => ({ ...p, text: p.text.replace(/\*\*|__/g, "") })).filter((p) => p.text);
}
