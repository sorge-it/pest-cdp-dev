# The reel of the README: the hook, the same 100 tests in 4 processes with pest-plugin-browser and
# Playwright, then with this package, then the medians of both stacks side by side from
# output/measure.txt, and the lines that install it.
# `make -C demo gif`. Width 1280 instead of 1200: the table of
# demo/app/compare.php, the last beat, is 78 columns wide, and 1200 holds fewer at this font size.

Output ../output/demo.gif

Set Shell bash
Set Theme "Catppuccin Mocha"
Set FontFamily "JetBrains Mono"
Set FontSize 22
Set Width 1280
Set Height 720
Set Padding 24
Set Margin 40
Set MarginFill "#674EFF"
Set WindowBar Colorful
Set BorderRadius 10
Set Framerate 24
Set TypingSpeed 25ms
Set CursorBlink false
# The real runs take longer than a reel may; the playback runs twice as fast.
Set PlaybackSpeed 2
# Each command waits for the prompt, so a slow run does not type into the output.
Set WaitPattern /^\$\s*$/
Set WaitTimeout 180s

# The first frame already holds the hook.
Hide
# VHS cannot type an emoji: the hook prints it from an escape, and the scripts print the others.
Type "export PS1='$ ' && clear && echo -e '\xF0\x9F\x93\xA6 \e[1;35mpest-plugin-browser-cdp\e[0m: Pest browser tests without Node or Playwright' && echo -e '\e[2m# 100 tests in 4 processes: pest-plugin-browser 5.3.0, then this package\e[0m'"
Enter
Wait
Show

Sleep 2s
Type "php same.php"
Enter
Wait
Sleep 1s
Type "php run.php original --processes=4   # Playwright on Node"
Enter
Wait
Sleep 1s
Type "php run.php cdp --processes=4        # no Node"
Enter
Wait
# The result of this package stays about 2 s, at twice the speed.
Sleep 4s
# The last beat: the medians of both stacks side by side, on screen for about 6 s before the reel
# starts again.
Type "clear && php compare.php"
Enter
Wait
Sleep 12s
