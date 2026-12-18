# Mystic Tarot artwork

The original set of 22 cards and six scenes is original line artwork authored for this project. The PHP/GD source uses geometry only: no stock, font, screenshot or external source illustration is embedded. The Mystic Tarot artwork and its reproducible generator share the project’s license.

- `cards/00.png` through `cards/21.png` correspond to fixed Major Arcana IDs (Roman numbers) in `resources/tarot/major_arcana.php`.
- `deck.png` is the illustrative card back scene; `love.png`, `work.png`, `choice.png`, `general.png` and `pair.png` are companion illustrations.
- To regenerate the cards and original scenes from the project root: `php tools/render-mystic-art.php`. PHP GD is only necessary for the generator and optional server-side collation, not to display any pre-rendered face or scene.


## Section art and animal totems

`numerology.png`, `personal-year.png`, `profile.png`, and `journal.png` are dedicated section scenes.
`totems/01.png`–`totems/09.png` depict the current totem animals by life-path result:
falcon, swan, fox, bear, dolphin, stag, owl, tiger, and whale.

These are original motifs drawn in PHP/GD, without external illustrations or fonts, and use the same project license. Regenerate just this set with `php tools/render-section-art.php`.
