# LacakWaskitha brand assets

**The Waskitha Trace** is the LacakWaskitha brand mark. A single continuous trace forms an **L** and a **W** from a shared origin inside a viewfinder-like corner. The rounded-square field makes it a tile; the tilted diamond at the end of the trace is the signal node — the finding surfaced by clear, traceable analysis.

Everything here is flat vector: no filters, gradients, embedded raster images, or external fonts.

## Files

| File                                       | Use                                                           |
| ------------------------------------------ | ------------------------------------------------------------- |
| `lacakwaskitha-tile.svg`                   | Primary tile mark on light and dark surfaces                  |
| `lacakwaskitha-mark.svg`                   | Transparent mark for light surfaces                           |
| `lacakwaskitha-mark-dark.svg`              | Transparent mark for dark surfaces                            |
| `lacakwaskitha-mark-mono.svg`              | Single-colour mark for stamps, embossing, or one-colour print |
| `lacakwaskitha-lockup-horizontal.svg`      | Horizontal lockup for light surfaces                          |
| `lacakwaskitha-lockup-horizontal-dark.svg` | Horizontal lockup for dark surfaces                           |
| `lacakwaskitha-lockup-stacked.svg`         | Stacked lockup for light surfaces                             |
| `lacakwaskitha-lockup-stacked-dark.svg`    | Stacked lockup for dark surfaces                              |

The site favicon lives at `public/favicon.svg`; the Apple touch icon at `public/apple-touch-icon.png` is rendered from the same tile geometry.

## Colour

| Token       | Hex       | Use                                                          |
| ----------- | --------- | ------------------------------------------------------------ |
| Pine        | `#06140F` | Tile field; primary text on light surfaces                   |
| Emerald     | `#34D399` | L-frame on the tile; "Waskitha" and tagline on dark surfaces |
| Emerald 700 | `#047857` | "Waskitha" and tagline on light surfaces                     |
| Mint        | `#ECFDF5` | W-trace on the tile; primary text on dark surfaces           |
| Signal lime | `#C7F464` | Signal node and beacon on dark or pine surfaces              |
| Signal ink  | `#4D7C0F` | Signal node and beacon on light surfaces (4.99:1 on white)   |

Do not replace Signal ink with Signal lime on light surfaces.

## Geometry

- Artboard: 64 × 64 units.
- Tile radius: 15 units.
- L-frame: 5.6-unit stroke, round caps and joins.
- W-trace: 5.4-unit stroke, round caps and joins, anchored to the top of the L.
- Signal node: 9.8-unit rounded square rotated 45° around the W's exit point at `(48.3, 17)`.
- Wordmark: Instrument Sans SemiBold, outlined, tracking `-0.014em`. "Lacak" is the primary colour, "Waskitha" is emerald, and the dot over the **i** is the signal beacon.
- Tagline: Instrument Sans Medium, outlined, uppercase, tracking `0.15em`.

## Usage

- Use the light variants on light backgrounds and the dark variants on dark backgrounds. When space is tight, use the tile mark alone.
- **Clear space:** at least 8 units on a 64-unit grid (about one L-frame stroke width) around the mark and lockups.
- **Minimum sizes:** tile mark 16 px (favicon) / 24 px in interfaces; horizontal lockup 220 px wide; stacked lockup 160 px wide. Below those widths, switch to the tile mark.
- **Do not** recolour, stretch, rotate, outline, or add effects to the assets. Do not set the wordmark in a different typeface or rearrange the colour split. The mono mark may be recoloured as a single flat colour where required.
