# HarfBuzz 12.3.2 and this port, function by function

Every method of the ported classes names its HarfBuzz counterparts in a `@harfbuzz <file> <function>` tag (`-`: none);
`tools/harfbuzz/check-map.php` checks the tags against the HarfBuzz source (HB_SRC) and writes the index at the end of
this file, `tools/harfbuzz/side.php <Class::method>` shows a method beside its HarfBuzz functions. Where the port's
structure follows HarfBuzz, HarfBuzz's own comments mark the steps (searchable in both).

Each HarfBuzz function, where the port does the same, and whether they agree line by line. Status: **same** (checked
line by line), **fixed** (a difference found and fixed, date), **differs** (known difference, not fixed), **missing**
(not ported), **to check** (not yet compared line by line). Every row that changes is checked with the whole
verification (docs/VERIFY.md).

## 1. Applying lookups (hb-ot-layout-gsubgpos.hh)

| HarfBuzz | Port (src/Internal) | Status | Notes |
|---|---|---|---|
| matcher_t::may_skip, may_match | OtShaper::skipKind, ignored, isDefaultIgnorable, isHidden; stepIdx | same (2026-11-03) | SKIP_YES/MAYBE/NO = 2/1/0; ZWNJ ignored in GPOS or in context with auto ZWNJ, ZWJ in context or with auto ZWJ; mask and syllable in may_match |
| skipping_iterator_t::next, prev | OtShaper::stepIdx, nextIdx, prevIdx | fixed 2026-11-03 | a glyph of another syllable no longer stops the scan when it may be skipped (it is MATCH_NO, as in HarfBuzz) |
| match_input | OtShaper::ligCompatible; gsubSub case 4, applyRules | fixed 2026-11-03 | ligature-component conditions (first_lig_id/comp, LIGBASE_MAY_SKIP), for ligatures and for context input alike |
| ligate_input | OtShaper::gsubSub case 4 ligation | same (2026-11-03) | lig props as one field (ligId, ligComp, numComps): mark props replace ligature-base props (a first attempt kept them and broke 54 Khmer cases); components_so_far; marks after the last component re-adjusted |
| apply_lookup (match_positions after nested lookups) | OtShaper::contextRules record loop | fixed 2026-11-03 | added glyphs become match positions |
| match_backtrack, match_lookahead | OtShaper::applyRules | same (2026-11-03) | context iterator: any mask, ZWJ skipped, ZWNJ as the feature says; lookahead from the last input glyph |
| ContextFormat1/2/3, ChainContextFormat1/2/3 | OtShaper::context, contextRules, applyRules | fixed 2026-11-03 | null ClassDef offset; input with ligature-component conditions; first rule that matches wins |
| would_apply | OtShaper::wouldSubstitute, wouldApplyContext | fixed 2026-11-03 | alternate and reverse chaining substitutions apply to one glyph too (only single and multiple did) |
| hb_ot_layout_lookup_accelerator / digest | OtShaper::firstCoverage | to check | performance only |

## 2. GSUB and GPOS subtables (OT/Layout/GSUB, OT/Layout/GPOS, hb-ot-layout-common.hh)

| HarfBuzz | Port | Status | Notes |
|---|---|---|---|
| SingleSubst 1/2 | gsubSub case 1 | fixed 2026-11-03 | format 2: an index beyond the substitutes is not applied (was read past the table) |
| MultipleSubst | gsubSub case 2 | fixed 2026-11-03 | an empty sequence deletes the glyph and the next one is shaped (it was skipped); component numbers as lig props (ligComp); class BASE for a ligature's components without GDEF: to check |
| AlternateSubst | gsubSub case 3 | same (2026-11-03) | feature value 1: the first alternate |
| LigatureSubst | gsubSub case 4 | see match_input, ligate_input | |
| ReverseChainSingleSubst | gsubSub case 8 | fixed 2026-11-03 | not applied from a context lookup (HarfBuzz: no chaining to this type) |
| SinglePos, PairPos 1/2 | gposSub cases 1, 2; applyValue | fixed 2026-11-03 | SinglePos 2: index beyond the values, PairPos 2: classes beyond the counts are not applied; advance after a pair as HarfBuzz (same result); device tables ignored, as HarfBuzz does without a ppem |
| CursivePos | gposSub case 3 | fixed 2026-11-03 (right to left) | |
| MarkBasePos (accept, issue 4124) | gposSub case 4; markBaseIdx, acceptBase | fixed 2026-11-03 | accept() by ligature id and component, not by multiple-substitution sequence |
| MarkLigPos | gposSub case 5 | same (2026-11-03) | component index from the mark's lig props |
| MarkMarkPos | gposSub case 6 | fixed 2026-11-03 (same ligature component) | |
| propagate_attachment_offsets | OtShaper::propagateAttachments | fixed 2026-11-03 (right to left) | |
| ClassDef 1/2 | OtShaper::classDef | fixed 2026-11-03 (empty and out-of-range ranges) | |
| Coverage 1/2 | OtShaper::coverage | fixed 2026-11-03 | HarfBuzz's binary search (duplicates, overlaps); format 2: an inverted range covers nothing and ids beyond the font are clamped, instead of rejecting the font |
| FeatureVariations, rvrn | (not ported) | missing | variable fonts are out of scope |

## 3. Normalization (hb-ot-shape-normalize.cc)

| HarfBuzz | Port | Status | Notes |
|---|---|---|---|
| decompose_current_character, decompose | OtShaper::hbDecompose | same | |
| decompose_multi_char_cluster, rounds 1 | OtShaper::decomposeClusters | fixed 2026-11-03 | a character and the marks after it |
| handle_variation_selector_cluster | OtShaper::applyVariationSequences | same (2026-11-03) | the variation glyph replaces base and selector (clusters merged); otherwise both pass; further selectors pass |
| reorder round (sort, shaper reorder_marks) | OtShaper::sortMarks; ArabicShaper::reorderMcm, reorderHebrew; Indic normalize | fixed 2026-11-03 | modified combining classes |
| recompose round | OtShaper::recompose | fixed 2026-11-03 | renumbered classes of Arabic MCM |
| CGJ unhide | OtShaper::markSkippableCgj | fixed 2026-11-03 | judged before recomposition |

## 4. The shaping pipeline (hb-ot-shape.cc)

| HarfBuzz | Port | Status | Notes |
|---|---|---|---|
| hb_form_clusters, hb_set_unicode_props (continuation) | OtShaper::formClusters | same (2026-11-03) | marks, emoji modifiers, regional indicator pairs, ZWJ + Extended_Pictographic, U+FF9E..FF9F, tags |
| hb_ensure_native_direction, final reverse | ArabicShaper::shapeRtl | same | |
| hb_ot_mirror_chars, rtlm | ArabicShaper::shapeRtl | same | |
| collect_features (stages, F_MANUAL_JOINERS), hb_set_fractions (stage 1 merged with the first features of the default, Hebrew and Arabic shapers) | OtShaper::shape (applyStage), preShaperStages, setFractions; all shapers | fixed 2026-11-03 | rvrn, required feature, ltra/ltrm and fractions before every shaper's stages (fractions swapped right to left). Default shaper: default shaper rewritten as HarfBuzz: rvrn and the required feature in stage 0, ltra/ltrm, fractions (numr, frac, dnom around U+2044), script then DFLT, dflt, latn; mark/mkmk manual joiners. rand (random alternates) not ported |
| hb_ot_shape_fallback_spaces | OtShaper::fallbackSpaceAdvance | same (2026-11-03) | em fractions, 4/18 em, figure, punctuation, narrow (half the space) |
| zero_width_marks (by GDEF late/early), adjust_mark_positioning_when_zeroing | OtShaper::shape, adjustMarksWhenZeroing; ArabicShaper | fixed 2026-11-03 | offsets adjusted only left to right, without GPOS, and without cross-stream kerning in a kern table; per-shaper modes: see the shapers |
| hb_ot_hide_default_ignorables | OtShaper::hideDefaultIgnorables | same (2026-11-03) | the space glyph, else deleted with clusters merged |
| hb_set_unicode_props, script guess | OtShaper::firstScriptedChar, scriptOf; Unicode | fixed 2026-11-03 | |
| hb_ot_layout_table_select_script (script tags, then DFLT, dflt, latn) | OtShaper::pickScriptFeatures; all shapers | fixed 2026-11-03 | the first script the table has, even without features (an empty DFLT was skipped); Khmer, Myanmar and USE had no fallback at all |
| cmap: find_best_subtable, symbol, font page | OtShaper::readCmap | fixed 2026-11-03 | legacy Arabic font pages |
| kern table (hb_ot_layout_kern, when GPOS has no kerning) | OtShaper::applyKernTable, kernValue; all shapers | fixed 2026-11-03 | OpenType kern formats 0 and 2, Apple kern format 0; pairs skipping marks, value split between advance and offset; right to left in visual order. Test fonts in tests/fixtures/kern |
| _hb_ot_shape_fallback_mark_position, recategorize_combining_class (no GPOS) | OtShaper::maybeFallbackMarks, fallbackMarkPosition, positionAroundBase, positionMark, glyphExtents, hbDefaultShaper | fixed 2026-11-03 | marks placed from glyf extents (lsb from hmtx) by recategorized combining classes, per ligature component; only where HarfBuzz uses its default, Arabic or Hebrew shaper (hb_ot_shaper_categorize, 91 scripts checked against its source). CFF fonts: extents from the charstring path as HarfBuzz cff1 (src/Internal/CffExtents.php; seac and arithmetic operators not supported: no extents). |

## 5. Shapers

| HarfBuzz | Port | Status | Notes |
|---|---|---|---|
| hb-ot-shaper-arabic.cc, hb-ot-shaper-arabic-fallback.hh | ArabicShaper (arabicFallbackShape, synthesizeArabicFallback) | same (2026-11-03) | fallback shaping ported: lookups synthesized from the presentation forms the font has (data/ArabicFallback.php from HarfBuzz's table), written as subtables after the font data and applied in HarfBuzz's order; Windows-1256 fonts not (off in HarfBuzz's default build) |
| hb-ot-shaper-hebrew.cc | ArabicShaper | same (2026-11-03) | mark order; compose_hebrew presentation forms when GPOS has no mark feature; gpos_tag: GPOS disabled unless its chosen script is hebr (fixed 2026-11-03: 231 of 300 strings differed with a DFLT-only GPOS) |
| hb_ot_shaper_categorize: Syriac with a DFLT GSUB script | ArabicShaper (kind dflt) | fixed 2026-11-03 | HarfBuzz's default shaper right to left: no joining, no mark reordering (176 of 300 strings differed) |
| hb-ot-shaper-indic.cc | IndicShaper | same (2026-11-03) | initial and final reordering, masks per position, features and stages, old spec (fixed: by the GSUB script chosen), long syllables (fixed): line by line as HarfBuzz. Category and position table: all 1,472 code points of the Indic ranges as HarfBuzz (tools/hb-indic-categories.cc dumps HarfBuzz's table). Known difference: Telugu text in a font without Telugu (all .notdef), a matra's advance |
| hb-ot-shaper-khmer.cc, hb-ot-shaper-myanmar.cc | SeaShaper | same (2026-11-03) | Khmer: masks, coeng + Ra (pref, cfar), pre-base vowels, feature stages and manual joiners; Myanmar: reph, base, positions, sort with cluster merges, left matras reversed. Syllable machines checked by tests only |
| hb-ot-shaper-use.cc | UseShaper | fixed 2026-11-03 | reorder_syllable_use: repha after the base, pre-base vowels moved only at component 0 of ligatures and multiple substitutions (lig_comp; was ligatures only). Category table and syllable machine checked by tests only |
| hb_ot_shaper_categorize: the USE list (88 scripts), Indic3 tags | UseShaper::useScript, IndicShaper::shapeIndic3; data/Scripts.php (tools/gen-scripts.py) | fixed 2026-11-24 | was Sinhala, Tibetan and Meetei Mayek only; other USE scripts were shaped with the default shaper, and dev3-style fonts with the Indic shaper |
| hb-ot-shaper-use.cc: data_create_use / setup_masks_use with an Arabic plan (has_arabic_joining) | UseShaper::joiningActions | fixed 2026-11-24 | Mongolian, N'Ko, Adlam, Mandaic, Manichaean, Psalter Pahlavi, Phags-pa, Hanifi Rohingya, Sogdian, Chorasmian, Old Uyghur: isol/init/medi/fina from the joining types (not by syllable); mongolian_variation_selectors |
| hb_script_get_horizontal_direction, hb_ot_mirror_chars, rtla/rtlm | UseShaper (right-to-left USE scripts), ArabicShaper::rtlKind 'dflt' (other right-to-left scripts: Thaana, Samaritan, ...) | fixed 2026-11-24 | 36 right-to-left scripts; Old Hungarian, Old Italic, Runic and Tifinagh are left to right (HB_DIRECTION_INVALID) |
| hb-ot-shaper-hangul.cc | OtShaper::hangulPreprocess, shape ($hangul) | same (2026-11-24) | composition and decomposition of L V T and LV T, tone marks (moved to the syllable start unless zero width; dotted circle), ljmo/vjmo/tjmo, calt off, normalization mode none, no mark zeroing, fallback positioning |
| zero_mark_widths_by_gdef (adjust_offsets_when_zeroing) | UseShaper, SeaShaper (Myanmar) | fixed 2026-11-24 | early zeroing kept the mark's place only in the default shaper; fonts without GPOS now get x_offset -= x_advance in USE and Myanmar too |
| hb_synthesize_glyph_classes | OtShaper::initClass | fixed 2026-11-24 | a nonspacing mark that is default-ignorable (Mongolian free variation selectors, CGJ, Khmer inherent vowels) is a base glyph |
| hb_unicode_funcs_t::is_default_ignorable | OtShaper::isDefaultIgnorable | fixed 2026-11-24 | the Hangul fillers (U+115F, U+1160, U+3164, U+FFA0), U+180F and U+1BCA0..1BCA3 are not hidden |
| _hb_preprocess_text_vowel_constraints (output_glyph) | IndicShaper::normalize ('u0') | fixed 2026-11-24 | the inserted dotted circle keeps the Unicode properties of the next character (a mark for fonts without GDEF classes) |
| hb-ot-shaper-thai.cc | OtShaper::thaiPreprocess, thaiPua... | same (2026-11-03) | SARA AM decomposition and reordering with cluster merges; PUA shaping when GSUB has no thai script (by HarfBuzz's Thai tests) |

<!-- index: generated by tools/harfbuzz/check-map.php --write from the @harfbuzz tags; do not edit -->
## Index: HarfBuzz function and port method

`php tools/harfbuzz/side.php <Class::method>` shows a method beside its HarfBuzz functions.

| HarfBuzz file | Function | Port |
|---|---|---|
| OT/Layout/Common/Coverage.hh | Coverage::get_coverage | OtShaper::coverage (src/Internal/OtShaperLayoutTables.php:29) |
| OT/Layout/GPOS/CursivePosFormat1.hh | reverse_cursive_minor_offset | OtShaper::reverseCursive (src/Internal/OtShaperLookups.php:721) |
| OT/Layout/GPOS/GPOS.hh | GPOS::position_finish_offsets | OtShaper::propagateAttachments (src/Internal/OtShaperLookups.php:742) |
| OT/Layout/GPOS/GPOS.hh | propagate_attachment_offsets | OtShaper::propagateAttachment (src/Internal/OtShaperLookups.php:789) |
| OT/Layout/GPOS/MarkBasePosFormat1.hh | MarkBasePosFormat1_2::accept | OtShaper::acceptBase (src/Internal/OtShaperMatching.php:264) |
| OT/Layout/GPOS/MarkBasePosFormat1.hh | MarkBasePosFormat1_2::apply | OtShaper::markBaseIdx (src/Internal/OtShaperMatching.php:239) |
| OT/Layout/GPOS/PosLookupSubTable.hh | PosLookupSubTable::dispatch | OtShaper::gposSub (src/Internal/OtShaperLookups.php:474) |
| OT/Layout/GPOS/ValueFormat.hh | ValueFormat::apply_value | OtShaper::applyValue (src/Internal/OtShaperLookups.php:700) |
| OT/Layout/GPOS/ValueFormat.hh | ValueFormat::get_len | OtShaper::vrSize (src/Internal/OtShaperLookups.php:685) |
| OT/Layout/GSUB/SubstLookupSubTable.hh | SubstLookupSubTable::dispatch | OtShaper::gsubSub (src/Internal/OtShaperLookups.php:237) |
| hb-algs.hh | hb_bsearch_impl | OtShaper::bsearch (src/Internal/OtShaperLayoutTables.php:128) |
| hb-buffer.cc | hb_buffer_t::clear_positions | OtShaper::mapGlyph (src/Internal/OtShaper.php:468)<br>OtShaper::adjustMarksWhenZeroing (src/Internal/OtShaperFallback.php:107) |
| hb-buffer.cc | hb_buffer_t::enter | OtShaper::startText (src/Internal/OtShaper.php:1491) |
| hb-buffer.cc | hb_buffer_t::guess_segment_properties | OtShaper::firstScriptedChar (src/Internal/OtShaper.php:1156) |
| hb-buffer.cc | hb_buffer_t::merge_out_clusters | OtShaper::mergeOutClusters (src/Internal/OtShaper.php:1350) |
| hb-buffer.hh | hb_buffer_t::merge_clusters | OtShaper::mergeInClusters (src/Internal/OtShaper.php:1051)<br>OtShaper::mergeClusterRange (src/Internal/OtShaper.php:1619)<br>IndicShaper::mc (src/Internal/IndicShaper.php:664) |
| hb-buffer.hh | hb_buffer_t::replace_glyphs | OtShaper::replaceGlyphs (src/Internal/OtShaper.php:1088) |
| hb-buffer.hh | hb_buffer_t::reverse_range | IndicShaper::reverse (src/Internal/IndicShaper.php:725) |
| hb-open-type.hh | SortedArrayOf::bfind | OtShaper::tagRecord (src/Internal/OtShaperLayoutTables.php:100) |
| hb-ot-cmap-table.hh | CmapSubtableFormat14::get_glyph_variant | OtShaper::readCmap14 (src/Internal/OtShaperFontTables.php:29) |
| hb-ot-cmap-table.hh | cmap::accelerator_t::get_variation_glyph | OtShaper::variationGlyph (src/Internal/OtShaperFontTables.php:61) |
| hb-ot-cmap-table.hh | cmap::find_best_subtable | OtShaper::readCmap (src/Internal/OtShaperFontTables.php:118) |
| hb-ot-kern-table.hh | KernSubTable::get_kerning | OtShaper::kernValue (src/Internal/OtShaperFontTables.php:547) |
| hb-ot-layout-common.hh | ClassDef::get_class | OtShaper::classDef (src/Internal/OtShaperLayoutTables.php:152) |
| hb-ot-layout-gsubgpos.hh | ChainContextFormat2_5::_apply | OtShaper::context (src/Internal/OtShaperMatching.php:288) |
| hb-ot-layout-gsubgpos.hh | ChainRuleSet::apply | OtShaper::contextRules (src/Internal/OtShaperMatching.php:304) |
| hb-ot-layout-gsubgpos.hh | ContextFormat2_5::_apply | OtShaper::context (src/Internal/OtShaperMatching.php:288) |
| hb-ot-layout-gsubgpos.hh | RuleSet::apply | OtShaper::contextRules (src/Internal/OtShaperMatching.php:304) |
| hb-ot-layout-gsubgpos.hh | apply_lookup | OtShaper::applyRules (src/Internal/OtShaperMatching.php:481) |
| hb-ot-layout-gsubgpos.hh | chain_context_apply_lookup | OtShaper::applyRules (src/Internal/OtShaperMatching.php:481) |
| hb-ot-layout-gsubgpos.hh | context_would_apply_lookup | OtShaper::wouldApplyContext (src/Internal/OtShaperLookups.php:183) |
| hb-ot-layout-gsubgpos.hh | hb_ot_apply_context_t::check_glyph_property | OtShaper::ignored (src/Internal/OtShaperMatching.php:35) |
| hb-ot-layout-gsubgpos.hh | match_class | OtShaper::matches (src/Internal/OtShaperMatching.php:460) |
| hb-ot-layout-gsubgpos.hh | match_coverage | OtShaper::matches (src/Internal/OtShaperMatching.php:460) |
| hb-ot-layout-gsubgpos.hh | match_glyph | OtShaper::matches (src/Internal/OtShaperMatching.php:460) |
| hb-ot-layout-gsubgpos.hh | match_input | OtShaper::ligCompatible (src/Internal/OtShaperMatching.php:175) |
| hb-ot-layout-gsubgpos.hh | matcher_t::may_match | OtShaper::skipKind (src/Internal/OtShaperMatching.php:76) |
| hb-ot-layout-gsubgpos.hh | matcher_t::may_skip | OtShaper::skipKind (src/Internal/OtShaperMatching.php:76) |
| hb-ot-layout-gsubgpos.hh | skipping_iterator_t::next | OtShaper::stepIdx (src/Internal/OtShaperMatching.php:101)<br>OtShaper::nextIdx (src/Internal/OtShaperMatching.php:215) |
| hb-ot-layout-gsubgpos.hh | skipping_iterator_t::prev | OtShaper::stepIdx (src/Internal/OtShaperMatching.php:101)<br>OtShaper::prevIdx (src/Internal/OtShaperMatching.php:226) |
| hb-ot-layout.cc | _hb_ot_layout_set_glyph_props | OtShaper::cls (src/Internal/OtShaper.php:439) |
| hb-ot-layout.cc | apply_forward | OtShaper::applyAt (src/Internal/OtShaperLookups.php:221) |
| hb-ot-layout.cc | apply_string | OtShaper::applyStage (src/Internal/OtShaperLookups.php:36) |
| hb-ot-layout.cc | hb_ot_layout_kern | OtShaper::applyKernTable (src/Internal/OtShaperFontTables.php:452) |
| hb-ot-layout.cc | hb_ot_layout_lookup_would_substitute | OtShaper::wouldSubstitute (src/Internal/OtShaperLookups.php:132) |
| hb-ot-layout.cc | hb_ot_layout_script_select_language | OtShaper::hasLanguageSystem (src/Internal/OtShaperLayoutTables.php:461)<br>OtShaper::langSysOffset (src/Internal/OtShaperLayoutTables.php:481) |
| hb-ot-layout.cc | hb_ot_layout_table_find_script | OtShaper::scriptOffset (src/Internal/OtShaperLayoutTables.php:113) |
| hb-ot-layout.cc | hb_ot_layout_table_select_script | OtShaper::pickScriptFeatures (src/Internal/OtShaperLayoutTables.php:354) |
| hb-ot-layout.cc | hb_ot_map_t::apply | OtShaper::applyStage (src/Internal/OtShaperLookups.php:36) |
| hb-ot-layout.hh | _hb_glyph_info_get_lig_comp | OtShaper::ligComp (src/Internal/OtShaperMatching.php:149) |
| hb-ot-layout.hh | _hb_glyph_info_get_lig_id | OtShaper::ligId (src/Internal/OtShaperMatching.php:140) |
| hb-ot-layout.hh | _hb_glyph_info_get_lig_num_comps | OtShaper::numComps (src/Internal/OtShaperMatching.php:161) |
| hb-ot-layout.hh | _hb_glyph_info_get_modified_combining_class | ArabicShaper::cc (src/Internal/ArabicShaper.php:136) |
| hb-ot-layout.hh | _hb_glyph_info_is_hidden | OtShaper::isHidden (src/Internal/OtShaperMatching.php:65) |
| hb-ot-layout.hh | _hb_glyph_info_is_unicode_mark | OtShaper::isUnicodeMark (src/Internal/OtShaperNormalize.php:87) |
| hb-ot-layout.hh | _hb_next_syllable | OtShaper::nextSyllable (src/Internal/OtShaper.php:338)<br>IndicShaper::bySyllable (src/Internal/IndicShaper.php:602)<br>UseShaper::groups (src/Internal/UseShaper.php:662) |
| hb-ot-map.cc | hb_ot_map_builder_t::compile | OtShaper::featureLookups (src/Internal/OtShaperLayoutTables.php:500) |
| hb-ot-shape-fallback.cc | _hb_ot_shape_fallback_mark_position | OtShaper::fallbackMarkPosition (src/Internal/OtShaperFallback.php:212) |
| hb-ot-shape-fallback.cc | _hb_ot_shape_fallback_mark_position_recategorize_marks | OtShaper::maybeFallbackMarks (src/Internal/OtShaperFallback.php:368) |
| hb-ot-shape-fallback.cc | _hb_ot_shape_fallback_spaces | OtShaper::fallbackSpaceAdvance (src/Internal/OtShaperFallback.php:28) |
| hb-ot-shape-fallback.cc | position_around_base | OtShaper::positionAroundBase (src/Internal/OtShaperFallback.php:250) |
| hb-ot-shape-fallback.cc | position_cluster_impl | OtShaper::fallbackMarkPosition (src/Internal/OtShaperFallback.php:212) |
| hb-ot-shape-fallback.cc | position_mark | OtShaper::positionMark (src/Internal/OtShaperFallback.php:318) |
| hb-ot-shape-fallback.cc | recategorize_combining_class | OtShaper::recategorizeClass (src/Internal/OtShaperFallback.php:148) |
| hb-ot-shape-normalize.cc | _hb_ot_shape_normalize | OtShaper::decomposeClusters (src/Internal/OtShaperNormalize.php:169)<br>OtShaper::recompose (src/Internal/OtShaperNormalize.php:229)<br>OtShaper::markSkippableCgj (src/Internal/OtShaperNormalize.php:303)<br>OtShaper::sortMarks (src/Internal/OtShaperNormalize.php:323)<br>IndicShaper::normalize (src/Internal/IndicShaper.php:234) |
| hb-ot-shape-normalize.cc | decompose | OtShaper::hbDecompose (src/Internal/OtShaperNormalize.php:126) |
| hb-ot-shape-normalize.cc | decompose_current_character | OtShaper::glyphOf (src/Internal/OtShaperFontTables.php:81) |
| hb-ot-shape-normalize.cc | decompose_multi_char_cluster | OtShaper::decomposeClusters (src/Internal/OtShaperNormalize.php:169) |
| hb-ot-shape-normalize.cc | handle_variation_selector_cluster | OtShaper::applyVariationSequences (src/Internal/OtShaperNormalize.php:33) |
| hb-ot-shape.cc | hb_form_clusters | OtShaper::formClusters (src/Internal/OtShaper.php:1205) |
| hb-ot-shape.cc | hb_ot_hide_default_ignorables | OtShaper::hideDefaultIgnorables (src/Internal/OtShaperFallback.php:60) |
| hb-ot-shape.cc | hb_ot_map_glyphs_fast | OtShaper::mapGlyph (src/Internal/OtShaper.php:468) |
| hb-ot-shape.cc | hb_ot_shape_collect_features | OtShaper::preShaperStages (src/Internal/OtShaper.php:602) |
| hb-ot-shape.cc | hb_ot_shape_internal | OtShaper::shapeAsDefault (src/Internal/OtShaper.php:99)<br>OtShaper::shape (src/Internal/OtShaper.php:889)<br>IndicShaper::shape (src/Internal/IndicShaper.php:445)<br>SeaShaper::shape (src/Internal/SeaShaper.php:101)<br>UseShaper::shape (src/Internal/UseShaper.php:322)<br>ArabicShaper::shape (src/Internal/ArabicShaper.php:107)<br>ArabicShaper::shapeRtlDefault (src/Internal/ArabicShaper.php:304)<br>ArabicShaper::shapeRtl (src/Internal/ArabicShaper.php:319) |
| hb-ot-shape.cc | hb_ot_shape_setup_masks_fraction | OtShaper::setFractions (src/Internal/OtShaper.php:558) |
| hb-ot-shape.cc | hb_set_unicode_props | OtShaper::formClusters (src/Internal/OtShaper.php:1205) |
| hb-ot-shape.cc | hb_synthesize_glyph_classes | OtShaper::initClass (src/Internal/OtShaper.php:482) |
| hb-ot-shaper-arabic-fallback.hh | arabic_fallback_plan_init_unicode | ArabicShaper::synthesizeArabicFallback (src/Internal/ArabicShaper.php:198) |
| hb-ot-shaper-arabic.cc | apply_stch | ArabicShaper::applyStch (src/Internal/ArabicShaper.php:587) |
| hb-ot-shaper-arabic.cc | arabic_fallback_shape | ArabicShaper::arabicFallbackShape (src/Internal/ArabicShaper.php:166) |
| hb-ot-shaper-arabic.cc | arabic_joining | UseShaper::joiningActions (src/Internal/UseShaper.php:149)<br>ArabicShaper::joining (src/Internal/ArabicShaper.php:677) |
| hb-ot-shaper-arabic.cc | data_create_arabic | ArabicShaper::hasArabicForms (src/Internal/ArabicShaper.php:92) |
| hb-ot-shaper-arabic.cc | mongolian_variation_selectors | UseShaper::joiningActions (src/Internal/UseShaper.php:149) |
| hb-ot-shaper-arabic.cc | reorder_marks_arabic | ArabicShaper::reorderMcm (src/Internal/ArabicShaper.php:693) |
| hb-ot-shaper-hangul.cc | preprocess_text_hangul | OtShaper::hangulPreprocess (src/Internal/OtShaperThaiHangul.php:34) |
| hb-ot-shaper-hebrew.cc | reorder_marks_hebrew | ArabicShaper::reorderHebrew (src/Internal/ArabicShaper.php:735) |
| hb-ot-shaper-indic-machine.hh | find_syllables_indic | IndicShaper::syllables (src/Internal/IndicShaper.php:407) |
| hb-ot-shaper-indic.cc | compose_indic | IndicShaper::normalize (src/Internal/IndicShaper.php:234) |
| hb-ot-shaper-indic.cc | consonant_position_from_face | IndicShaper::consonantPosition (src/Internal/IndicShaper.php:205) |
| hb-ot-shaper-indic.cc | data_create_indic | IndicShaper::setupScript (src/Internal/IndicShaper.php:111) |
| hb-ot-shaper-indic.cc | decompose_indic | IndicShaper::normalize (src/Internal/IndicShaper.php:234) |
| hb-ot-shaper-indic.cc | final_reordering_indic | IndicShaper::eachSyllable (src/Internal/IndicShaper.php:625) |
| hb-ot-shaper-indic.cc | final_reordering_syllable_indic | IndicShaper::finalReorder (src/Internal/IndicShaper.php:975) |
| hb-ot-shaper-indic.cc | initial_reordering_consonant_syllable | IndicShaper::initialReorder (src/Internal/IndicShaper.php:736) |
| hb-ot-shaper-indic.cc | initial_reordering_indic | IndicShaper::eachSyllable (src/Internal/IndicShaper.php:625) |
| hb-ot-shaper-indic.cc | initial_reordering_standalone_cluster | IndicShaper::initialReorder (src/Internal/IndicShaper.php:736) |
| hb-ot-shaper-indic.cc | is_consonant | IndicShaper::isCons (src/Internal/IndicShaper.php:168) |
| hb-ot-shaper-indic.cc | is_halant | IndicShaper::isHalant (src/Internal/IndicShaper.php:673)<br>IndicShaper::halantAt (src/Internal/IndicShaper.php:715) |
| hb-ot-shaper-indic.cc | is_one_of | IndicShaper::ligNoMult (src/Internal/IndicShaper.php:682)<br>IndicShaper::oneOf (src/Internal/IndicShaper.php:692)<br>IndicShaper::oneOfAt (src/Internal/IndicShaper.php:703) |
| hb-ot-shaper-indic.cc | set_indic_properties | IndicShaper::cat (src/Internal/IndicShaper.php:160) |
| hb-ot-shaper-khmer.cc | reorder_consonant_syllable | SeaShaper::khmerReorder (src/Internal/SeaShaper.php:282) |
| hb-ot-shaper-khmer.cc | set_khmer_properties | SeaShaper::letter (src/Internal/SeaShaper.php:81) |
| hb-ot-shaper-myanmar.cc | initial_reordering_consonant_syllable | SeaShaper::myanmarReorder (src/Internal/SeaShaper.php:330) |
| hb-ot-shaper-myanmar.cc | set_myanmar_properties | SeaShaper::letter (src/Internal/SeaShaper.php:81) |
| hb-ot-shaper-syllabic.cc | hb_syllabic_insert_dotted_circles | OtShaper::dottedCircleSyllables (src/Internal/OtShaper.php:1590) |
| hb-ot-shaper-thai.cc | do_thai_pua_shaping | OtShaper::thaiPua (src/Internal/OtShaperThaiHangul.php:251) |
| hb-ot-shaper-thai.cc | get_consonant_type | OtShaper::thaiConsonantType (src/Internal/OtShaperThaiHangul.php:197) |
| hb-ot-shaper-thai.cc | get_mark_type | OtShaper::thaiMarkType (src/Internal/OtShaperThaiHangul.php:215) |
| hb-ot-shaper-thai.cc | preprocess_text_thai | OtShaper::isAboveBaseMark (src/Internal/OtShaper.php:1380)<br>OtShaper::thaiPreprocess (src/Internal/OtShaperThaiHangul.php:156) |
| hb-ot-shaper-thai.cc | thai_pua_shape | OtShaper::thaiPuaShape (src/Internal/OtShaperThaiHangul.php:235) |
| hb-ot-shaper-use-machine.hh | find_syllables_use | UseShaper::scan (src/Internal/UseShaper.php:313) |
| hb-ot-shaper-use-table.hh | hb_use_get_category | UseShaper::category (src/Internal/UseShaper.php:290) |
| hb-ot-shaper-use.cc | collect_features_use | UseShaper::shapeUse (src/Internal/UseShaper.php:371) |
| hb-ot-shaper-use.cc | is_halant_use | UseShaper::isHalantUse (src/Internal/UseShaper.php:689) |
| hb-ot-shaper-use.cc | record_pref_use | UseShaper::shapeUse (src/Internal/UseShaper.php:371) |
| hb-ot-shaper-use.cc | record_rphf_use | UseShaper::shapeUse (src/Internal/UseShaper.php:371) |
| hb-ot-shaper-use.cc | reorder_syllable_use | UseShaper::reorderUse (src/Internal/UseShaper.php:699) |
| hb-ot-shaper-use.cc | setup_syllables_use | UseShaper::shapeUse (src/Internal/UseShaper.php:371) |
| hb-ot-shaper-vowel-constraints.cc | _hb_preprocess_text_vowel_constraints | IndicShaper::normalize (src/Internal/IndicShaper.php:234) |
| hb-ot-shaper.hh | hb_ot_shaper_categorize | OtShaper::chosenGsubScript (src/Internal/OtShaper.php:79)<br>OtShaper::hbDefaultShaper (src/Internal/OtShaper.php:735)<br>IndicShaper::shapeIndic3 (src/Internal/IndicShaper.php:438)<br>UseShaper::useScript (src/Internal/UseShaper.php:195)<br>UseShaper::shapeRtlDefault (src/Internal/UseShaper.php:239)<br>UseShaper::shapeIndic3 (src/Internal/UseShaper.php:348)<br>ArabicShaper::rtlKind (src/Internal/ArabicShaper.php:69) |
| hb-ot-tag.cc | hb_ot_tags_from_language | OtShaper::setLanguage (src/Internal/OtShaperLayoutTables.php:373)<br>OtShaper::languageTags (src/Internal/OtShaperLayoutTables.php:392) |
| hb-unicode.hh | hb_unicode_funcs_t::is_default_ignorable | OtShaper::isDefaultIgnorable (src/Internal/OtShaper.php:504) |
| hb-unicode.hh | hb_unicode_funcs_t::is_variation_selector | OtShaper::isVs (src/Internal/OtShaperFontTables.php:110)<br>OtShaper::isVariationSelector (src/Internal/OtShaperNormalize.php:158) |
| hb-unicode.hh | hb_unicode_funcs_t::modified_combining_class | OtShaper::hbMcc (src/Internal/OtShaperNormalize.php:71)<br>OtShaper::ccc (src/Internal/OtShaperNormalize.php:271)<br>ArabicShaper::mcc (src/Internal/ArabicShaper.php:145) |

No HarfBuzz counterpart (font reading, the port's buffer and data helpers): ArabicShaper::__construct, ArabicShaper::ad, IndicShaper::__construct, IndicShaper::blocksInit, IndicShaper::isMarkGc, IndicShaper::scriptOfText, OtShaper::__construct, OtShaper::applyEdgeMergesAfter, OtShaper::applyEdgeMergesBefore, OtShaper::at, OtShaper::attachmentPending, OtShaper::compareRange, OtShaper::corrupt, OtShaper::dropBrokenLayoutTable, OtShaper::firstCoverage, OtShaper::glyphExtents, OtShaper::glyphTexts, OtShaper::hasGlyph, OtShaper::hasScript, OtShaper::inRanges, OtShaper::isMn, OtShaper::lookup, OtShaper::missing, OtShaper::moveGlyph, OtShaper::norm, OtShaper::readGdef, OtShaper::readHmtx, OtShaper::readLayout, OtShaper::rec, OtShaper::resolveMatchers, OtShaper::s16, OtShaper::scanSyllables, OtShaper::scriptKeyOf, OtShaper::scriptLookups, OtShaper::scriptOf, OtShaper::setPos, OtShaper::splitFontPath, OtShaper::stepAfter, OtShaper::t, OtShaper::u16, OtShaper::u32, OtShaper::u8, OtShaper::unicodeToMacroman, OtShaper::wholeMatch, SeaShaper::longest, SeaShaper::seaScript, UseShaper::arabicData, UseShaper::loadUse, UseShaper::scripts, UseShaper::setForm, UseShaper::useName.
<!-- index end -->
