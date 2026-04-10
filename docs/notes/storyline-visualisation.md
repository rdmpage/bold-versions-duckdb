# StoryFlow-style visualisation for BIN composition

## Idea

Replace the current Graphviz box-and-cluster approach for BIN composition graphs with a StoryFlow-style storyline visualisation (Liu et al., 2013 — see `docs/reading/infovis2013-2.pdf`).

Each processid becomes a continuous horizontal line flowing left-to-right through time. Lines that share a BIN at a given snapshot are bundled together; when a barcode moves to a different BIN the line diverges from its group and joins another. Coloured contours around bundles indicate BIN membership.

## Why this would be better

- **Continuous lines** make it easier to follow individual barcodes through time, compared to repeated labelled boxes in Graphviz.
- **Bundling/unbundling** visually emphasises the moments when BINs split or merge.
- **Crossing minimisation** reduces clutter for BINs with many members. The barycenter heuristic (already explored in `bold-versions/junk/s2.php` and `s4.php`) is a starting point.
- **Contours** around BIN groups are more readable than Graphviz cluster boxes, especially when BINs contain many barcodes.

## What it would take

This is a non-trivial implementation:

1. **Layout algorithm** — ordering entities at each time step to minimise line crossings. The StoryFlow paper uses a hybrid discrete/continuous optimisation. A simpler starting point is the barycenter heuristic (already prototyped in the old project's `junk/s2.php`).

2. **Alignment** — keeping lines straight when a barcode stays in the same BIN across consecutive snapshots, to reduce visual wiggles.

3. **Rendering** — custom SVG output (PHP or JavaScript). Graphviz can't produce this kind of layout. The old project had SVG prototypes in `junk/s.php` and `junk/s3.php` (Bezier curves).

4. **Gap handling** — some barcodes appear or disappear at different snapshots. The old project's `junk/s4.php` has a `compute_layout_with_gaps()` function that addresses this.

## Prior art in this repo

- `docs/reading/infovis2013-2.pdf` — the StoryFlow paper
- `/Users/rpage/Development/bold-versions/junk/s2.php` — barycenter heuristic layout
- `/Users/rpage/Development/bold-versions/junk/s3.php` — Bezier curve SVG rendering
- `/Users/rpage/Development/bold-versions/junk/s4.php` — gap-aware layout with real BIN data

## When to tackle this

After the core analysis pipeline is stable and we've identified which BINs have the most interesting stories. The current Graphviz approach works for exploration; the StoryFlow approach would be for presentation-quality figures.
