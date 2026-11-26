package incus

import (
	"context"
	"reflect"
	"testing"
)

// The KIWI store template (ADR-0018, addendum "Stack") needs ctype, iconv, mbstring, openssl, pdo, pdo_mysql, json, tokenizer, xml, dom, simplexml,
// fileinfo, intl, imagick, sodium, curl and zip. Debian's php-common brings ctype, iconv, openssl, pdo, tokenizer, fileinfo, sodium and json; the base
// set of a PHP website covers the rest except imagick, which the stack asks for as an extension of the website.
func TestPhpExtraPackagesNeedsOnlyImagickForTheKiwiSet(t *testing.T) {
	got := phpExtraPackages([]string{"imagick", "intl", "sodium", "zip", "pdo_mysql", "mbstring", "curl", "xml"})
	if want := []string{"php-imagick"}; !reflect.DeepEqual(got, want) {
		t.Fatalf("extra packages = %v, want %v (everything else is part of the base set)", got, want)
	}
}

func TestDeployPhpInstallsImagickAndTheBaseSetForTheKiwiExtensions(t *testing.T) {
	m, b := newMock(t)
	createCell(t, b, cellA)
	status := 200
	b.healthURL = healthServer(t, &status)
	m.exec = phpExec("8.4")
	a := phpDeployArgs()
	a.Php.Extensions = []string{"imagick", "intl", "sodium", "zip", "pdo_mysql"}
	if _, err := b.WorkloadDeploy(context.Background(), a); err != nil {
		t.Fatal(err)
	}
	if !m.saw("apt-get -o DPkg::Lock::Timeout=300 install -y -q --no-install-recommends php-imagick") {
		t.Errorf("php-imagick is not installed: %v", m.execLog())
	}
	if !m.saw("php-fpm php-cli php-mysql php-xml php-mbstring php-curl php-gd php-zip php-intl") {
		t.Errorf("base set of the PHP website changed: %v", m.execLog())
	}
}
