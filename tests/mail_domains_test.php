<?php
require_once __DIR__ . '/_lib.php';
[$db, $cfg] = testStart();

check('domain lists: lower case, no @ or *., no junk, no duplicates',
      userEmailDomainList(" Mailinator.com, @yopmail.com\n*.temp-mail.org  not_a_domain x mailinator.com .grr.la. ")
      === ['mailinator.com', 'yopmail.com', 'temp-mail.org', 'grr.la']);
$deny = ['users_email_deny_enabled' => '1', 'users_email_deny' => "mailinator.com\nyopmail.com"];
check('a blocked domain is refused', userEmailDomainCheck($deny, 'someone@Mailinator.com') === 'email_domain_blocked');
check('… and its subdomains', userEmailDomainCheck($deny, 'someone@mx.mailinator.com') === 'email_domain_blocked');
check('… but not a domain that only ends the same way', userEmailDomainCheck($deny, 'someone@notmailinator.com') === null);
check('a blocked list that is switched off blocks nothing', userEmailDomainCheck(['users_email_deny' => 'mailinator.com'], 'a@mailinator.com') === null);
$allow = ['users_email_allow_enabled' => '1', 'users_email_allow' => "gmail.com\nwp.pl"];
check('an allowed provider passes', userEmailDomainCheck($allow, 'a@gmail.com') === null && userEmailDomainCheck($allow, 'a@wp.pl') === null);
check('any other provider is refused while the allowed list is on', userEmailDomainCheck($allow, 'a@example.org') === 'email_domain_not_allowed');
check('an empty allowed list refuses nobody', userEmailDomainCheck(['users_email_allow_enabled' => '1', 'users_email_allow' => ''], 'a@example.org') === null);
check('a blocked domain loses even when it is also allowed',
      userEmailDomainCheck($allow + ['users_email_deny_enabled' => '1', 'users_email_deny' => 'gmail.com'], 'a@gmail.com') === 'email_domain_blocked');

$def = settingsFresh();
check('both filters ship switched off', ($def['users_email_allow_enabled'] ?? '') === '0' && ($def['users_email_deny_enabled'] ?? '') === '0');
check('the suggested lists are valid domains, every one of them',
      count(userEmailDomainList($def['users_email_deny'] ?? '')) === count(explode("\n", $def['users_email_deny'] ?? ''))
      && count(userEmailDomainList($def['users_email_allow'] ?? '')) === count(explode("\n", $def['users_email_allow'] ?? ''))
      && count(explode("\n", $def['users_email_deny'] ?? '')) >= 30 && in_array('gmail.com', explode("\n", $def['users_email_allow'] ?? ''), true));

$save = static fn(string $list): array => testRoute('admin/save_settings', ['panel' => true, 'body' => ['users_email_deny' => $list, 'current_password' => (string)getenv('SMOKE_ADMIN_PASS')]]);
$r = $save(" Mailinator.com, @yopmail.com\n*.temp-mail.org  nonsense mailinator.com");
check('a list is saved the way it is read', $r['code'] === 200 && getSettings($db, true)['users_email_deny'] === "mailinator.com\nyopmail.com\ntemp-mail.org", $r['text']);
$r = $save('nonsense');
check('… and one without a single domain is not saved', $r['code'] === 400 && getSettings($db, true)['users_email_deny'] === "mailinator.com\nyopmail.com\ntemp-mail.org", $r['text']);

finish();
