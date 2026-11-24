<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;
use Lanyard\Lanyard;

/**
 * A relying party. A null secret is a public client (none are registered
 * yet). previous_secret is the secret it replaced, still accepted until
 * previous_secret_expires_at. access is who may use it: everyone, or only
 * the groups and people assigned to it (client_assignments); requestable,
 * whether someone it doesn't admit may ask to use it (access_requests);
 * min_acr, the least level anyone signs in to it at (null: none of its own);
 * claim_map, the claims of its own it gets with the profile scope, each
 * read from a path on the host's user model (null: none);
 * initiate_login_uri, where the launcher sends someone to sign in to it
 * (OIDC Core 4; null: the launcher doesn't link to it); first_party,
 * whether people sign in to it without being asked to consent
 * (Lanyard\Consent\Consents); metadata_document, whether Lanyard stored it
 * from the metadata document its ID is the URL of
 * (Lanyard\Clients\MetadataDocuments), fetched at
 * metadata_document_fetched_at and kept until metadata_document_expires_at.
 *
 * previous_secret_expires_at and the metadata document's times are in UTC
 * (Lanyard\Support\UtcDateTime), as dateTime columns, which no database
 * converts through its session's zone.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create(Lanyard::table('clients'), function (Blueprint $table) {
            $table->string('id')->primary();
            $table->string('name');
            $table->string('secret')->nullable();
            $table->string('previous_secret')->nullable();
            $table->dateTime('previous_secret_expires_at')->nullable();
            $table->json('redirect_uris');
            $table->json('post_logout_redirect_uris');
            $table->string('backchannel_logout_uri')->nullable();
            $table->json('grant_types');
            $table->json('scopes');
            $table->string('sector')->nullable();
            $table->boolean('require_pkce')->default(true);
            $table->boolean('revoked')->default(false);
            $table->string('access', 16)->default('assigned');
            $table->boolean('requestable')->default(false);
            $table->string('min_acr')->nullable();
            $table->json('claim_map')->nullable();
            $table->boolean('claim_groups_named')->default(false);
            $table->string('initiate_login_uri')->nullable();
            $table->boolean('first_party')->default(true);
            $table->boolean('metadata_document')->default(false);
            $table->dateTime('metadata_document_fetched_at')->nullable();
            $table->dateTime('metadata_document_expires_at')->nullable();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists(Lanyard::table('clients'));
    }
};
