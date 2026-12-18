# Mystic Tarot artwork

All 28 illustrations in this directory are original line artwork authored for this project. The PHP/GD source uses geometry only: no stock, font, screenshot or external source illustration is embedded. The Mystic Tarot artwork and its reproducible generator share the project’s license.

- `cards/00.png` through `cards/21.png` correspond to fixed Major Arcana IDs (Roman numbers) in `resources/tarot/major_arcana.php`.
- `deck.png` is the illustrative card back scene; `love.png`, `work.png`, `choice.png`, `general.png` and `pair.png` are companion illustrations.
- To regenerate everything from the project root: `php tools/render-mystic-art.php`. PHP GD is only necessary for the generator and optional server-side collation, not to display any pre-rendered face or scene.
