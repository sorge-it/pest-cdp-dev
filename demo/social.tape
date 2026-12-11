# The social preview of the GitHub repository, in the look of the reel: the hook and the medians of
# each stack from output/measure.txt, 1280 × 640. `make -C demo png`.

Set Shell bash
Set Theme "Catppuccin Mocha"
Set FontFamily "JetBrains Mono"
Set FontSize 18
Set Width 1280
Set Height 640
Set Padding 24
Set Margin 40
Set MarginFill "#674EFF"
Set WindowBar Colorful
Set BorderRadius 10
Set CursorBlink false

Hide
Type "export PS1='$ ' && php social.php && sleep 120"
Enter
# Wait for the last line, not for a fixed time.
Wait+Screen@30s /demo\/output\/measure.txt/
Show
Sleep 500ms

Screenshot ../output/social.png
# One run ended without the file. The wait gives VHS time to write it.
Sleep 1s
