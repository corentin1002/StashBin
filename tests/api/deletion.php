<?php
// delete.php and the token it asks for.
declare(strict_types=1);

group('Deletion link');

test('deletes the secret with a valid token and an open session', function () use ($http, $token) {
    $d = $http->createSecret([], $token)->json();
    $res = $http->deleteByToken($d['id'], $d['delete_token']);
    assert_eq(200, $res->status, 'deletion accepted');
    assert_contains('Secret supprimé', $res->body, 'confirmation shown');
    assert_eq(404, $http->get('/api.php?id=' . $d['id'])->status, 'secret really deleted');
    assert_eq(404, $http->deleteByToken($d['id'], $d['delete_token'])->status, 'and there is nothing left to delete');
});

test('a wrong token is refused (403) and the secret survives', function () use ($http, $token) {
    $d = $http->createSecret([], $token)->json();
    foreach ([str_repeat('x', 24), '', substr($d['delete_token'], 0, 23)] as $wrong) {
        assert_eq(403, $http->deleteByToken($d['id'], $wrong)->status, "\"$wrong\" refused");
    }
    assert_eq(200, $http->get('/api.php?id=' . $d['id'])->status, 'secret intact');
});

test('opening a deletion link deletes nothing: the page asks first', function () use ($http, $token) {
    // A GET is all a chat application's link preview ever sends.
    $d = $http->createSecret([], $token)->json();
    $page = $http->get('/delete.php?id=' . $d['id'] . '&token=' . $d['delete_token']);
    assert_eq(200, $page->status, 'the confirmation page');
    assert_contains('Supprimer ce secret', $page->body, 'with a button to press');
    assert_eq(200, $http->get('/api.php?id=' . $d['id'])->status, 'secret intact');
});

test('the links handed out before still lead there, and no longer delete by themselves', function () use ($http, $token) {
    $d = $http->createSecret([], $token)->json();
    $res = $http->get('/api.php?id=' . $d['id'] . '&delete=' . $d['delete_token']);
    assert_eq(302, $res->status, 'redirect');
    assert_eq('delete.php?id=' . $d['id'] . '#' . $d['delete_token'], $res->header('Location'), 'the token moved behind the #');
    assert_eq(200, $http->get('/api.php?id=' . $d['id'])->status, 'secret intact');
});

test('a deletion without the CSRF token is refused (403)', function () use ($http, $token) {
    $d = $http->createSecret([], $token)->json();
    assert_eq(403, $http->deleteByToken($d['id'], $d['delete_token'], 'wrong')->status, 'refused');
    assert_eq(200, $http->get('/api.php?id=' . $d['id'])->status, 'secret intact');
});

test('an anonymous visitor holding the right token is sent to the sign-in page', function () use ($http, $token, $base) {
    $d = $http->createSecret([], $token)->json();
    $anon = new Http($base);
    $anon->get('/delete.php?id=' . $d['id']);
    assert_contains('rouvrez le lien de suppression', $anon->get('/login.php')->body, 'told to come back to the link');
    foreach ([$anon->get('/delete.php?id=' . $d['id']), $anon->deleteByToken($d['id'], $d['delete_token'], 'x')] as $res) {
        assert_eq(302, $res->status, 'redirect to login.php');
        assert_contains('login.php', (string) $res->header('Location'), 'redirect target');
    }
    assert_eq(200, $http->get('/api.php?id=' . $d['id'])->status, 'secret not deleted by the anonymous visitor');
});
