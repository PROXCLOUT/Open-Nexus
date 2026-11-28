package ops

// ComposerRelease is the pinned Composer (LTS line 2.8) that nexusd puts at /usr/local/bin/composer of a cell with PHP, so that
// `composer install` works in the web terminal and in build scripts. The sum is that of
// https://getcomposer.org/download/<Version>/composer.phar (identical to the published composer.phar.sha256sum); a different file is refused.
var ComposerRelease = struct{ Version, SHA256 string }{
	Version: "2.8.12",
	SHA256:  "f446ea719708bb85fcbf4ef18def5d0515f1f9b4d703f6d820c9c1656e10a2f2",
}
