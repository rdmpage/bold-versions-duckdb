#!/usr/bin/env python3
"""Convert a ChatGPT conversation saved as HTML into Markdown.

Usage:
    python3 chatgpt_html_to_md.py input.html [output.md]

If output.md is omitted, writes to stdout.
"""

import re
import sys
from html.parser import HTMLParser


class ChatGPTExtractor(HTMLParser):
    """Extract conversation turns from ChatGPT HTML export."""

    HEADING_TAGS = {"h1", "h2", "h3", "h4", "h5", "h6"}
    SKIP_TAGS = {"svg", "button", "style", "script", "use"}

    # Language labels that appear in ChatGPT code block headers
    LANG_LABELS = {
        "sql", "bash", "python", "javascript", "typescript", "json",
        "yaml", "toml", "shell", "sh", "text", "csv", "tsv", "html",
        "css", "markdown", "md", "r", "ruby", "go", "rust", "java",
        "c", "cpp", "c++", "plaintext", "xml",
    }

    def __init__(self):
        super().__init__()
        self.turns = []
        self.current_role = None
        self.in_message = False
        self.in_skip = 0
        self.in_code_block = False
        self.code_block_lang = ""
        self.code_has_content = False
        self.code_fence_pending = False
        self.text_parts = []
        self.tag_stack = []
        self.list_stack = []

    def _finalize_current(self):
        """Save accumulated text as a turn."""
        if self.current_role and self.text_parts:
            text = "".join(self.text_parts)
            text = re.sub(r"\n{3,}", "\n\n", text)
            text = text.strip()
            if text:
                self.turns.append((self.current_role, text))
        self.text_parts = []

    def _emit_code_fence(self):
        """Emit the opening ``` fence if pending."""
        if self.code_fence_pending:
            lang = self.code_block_lang.lower()
            self.text_parts.append(f"\n\n```{lang}\n")
            self.code_fence_pending = False

    def handle_starttag(self, tag, attrs):
        attrs_dict = dict(attrs)
        tag_lower = tag.lower()

        if tag_lower in self.SKIP_TAGS:
            self.in_skip += 1
            return

        if self.in_skip:
            return

        # Detect conversation turns
        role = attrs_dict.get("data-message-author-role")
        if role in ("user", "assistant"):
            self._finalize_current()
            self.current_role = role
            self.in_message = True
            self.text_parts = []

        if not self.in_message:
            return

        self.tag_stack.append(tag_lower)

        # <br> → newline (critical inside code blocks)
        if tag_lower == "br":
            if self.in_code_block:
                self._emit_code_fence()
            self.text_parts.append("\n")
            return

        # Code block start
        if tag_lower == "pre":
            self.in_code_block = True
            self.code_block_lang = ""
            self.code_has_content = False
            self.code_fence_pending = True
            return

        # Language hint from <code class="language-xxx">
        if tag_lower == "code" and self.in_code_block:
            cls = attrs_dict.get("class", "")
            lang_match = re.search(r"language-(\S+)", cls)
            if lang_match:
                self.code_block_lang = lang_match.group(1)
            return

        # Inline code
        if tag_lower == "code" and not self.in_code_block:
            self.text_parts.append("`")

        # Headings
        if tag_lower in self.HEADING_TAGS:
            level = int(tag_lower[1])
            self.text_parts.append(f"\n\n{'#' * level} ")

        # Bold / italic
        if tag_lower == "strong":
            self.text_parts.append("**")
        if tag_lower == "em":
            self.text_parts.append("*")

        # Lists
        if tag_lower in ("ul", "ol"):
            self.list_stack.append({"type": tag_lower, "count": 0})

        if tag_lower == "li" and self.list_stack:
            lst = self.list_stack[-1]
            lst["count"] += 1
            indent = "  " * (len(self.list_stack) - 1)
            if lst["type"] == "ol":
                self.text_parts.append(f"\n{indent}{lst['count']}. ")
            else:
                self.text_parts.append(f"\n{indent}- ")

        # Paragraphs (outside code blocks)
        if tag_lower == "p" and not self.in_code_block:
            self.text_parts.append("\n\n")

        # Horizontal rule
        if tag_lower == "hr":
            self.text_parts.append("\n\n---\n\n")

        # Table elements
        if tag_lower == "tr":
            self.text_parts.append("\n| ")

    def handle_endtag(self, tag):
        tag_lower = tag.lower()

        if tag_lower in self.SKIP_TAGS:
            self.in_skip = max(0, self.in_skip - 1)
            return

        if self.in_skip or not self.in_message:
            return

        if self.tag_stack and self.tag_stack[-1] == tag_lower:
            self.tag_stack.pop()

        # Close code block
        if tag_lower == "pre" and self.in_code_block:
            self._emit_code_fence()  # in case block was empty
            self.text_parts.append("\n```\n")
            self.in_code_block = False

        # Inline code close
        if tag_lower == "code" and not self.in_code_block:
            self.text_parts.append("`")

        if tag_lower == "strong":
            self.text_parts.append("**")
        if tag_lower == "em":
            self.text_parts.append("*")

        if tag_lower in ("ul", "ol") and self.list_stack:
            self.list_stack.pop()
            self.text_parts.append("\n")

        if tag_lower in ("td", "th"):
            self.text_parts.append(" | ")

        if tag_lower == "thead":
            self.text_parts.append("\n|---|")

    def handle_data(self, data):
        if self.in_skip or not self.in_message:
            return

        # Skip screen-reader labels
        if data.strip() in ("You said:", "ChatGPT said:"):
            return

        # Inside a code block
        if self.in_code_block:
            stripped = data.strip()
            # Detect language label in code block header (before any code)
            if (not self.code_has_content
                    and self.code_fence_pending
                    and stripped.lower() in self.LANG_LABELS):
                self.code_block_lang = stripped.lower()
                return
            # Skip "Copy" button text that leaks through
            if stripped == "Copy":
                return
            # Emit fence before first real code content
            self._emit_code_fence()
            if stripped:
                self.code_has_content = True
            self.text_parts.append(data)
            return

        self.text_parts.append(data)

    def close(self):
        self._finalize_current()
        super().close()


def turns_to_markdown(turns):
    """Format extracted turns as a Markdown document."""
    lines = ["# ChatGPT Conversation: BOLD Snapshots with DuckDB\n"]
    for role, text in turns:
        if role == "user":
            lines.append(f"\n---\n\n## User\n\n{text}\n")
        else:
            lines.append(f"\n## ChatGPT\n\n{text}\n")
    return "\n".join(lines)


def main():
    if len(sys.argv) < 2:
        print(f"Usage: {sys.argv[0]} input.html [output.md]", file=sys.stderr)
        sys.exit(1)

    input_path = sys.argv[1]
    output_path = sys.argv[2] if len(sys.argv) > 2 else None

    with open(input_path, "r", encoding="utf-8") as f:
        html = f.read()

    parser = ChatGPTExtractor()
    parser.feed(html)
    parser.close()

    md = turns_to_markdown(parser.turns)

    if output_path:
        with open(output_path, "w", encoding="utf-8") as f:
            f.write(md)
        print(f"Wrote {len(parser.turns)} turns to {output_path}", file=sys.stderr)
    else:
        print(md)


if __name__ == "__main__":
    main()
