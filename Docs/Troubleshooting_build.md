# Troubleshooting builds

## Authentication errors with git

### remote: HTTP Basic: Access denied

Configure token-based authentication in the `composer_auth` settings of your Composer build variant:

```
{
	"github-oauth": {
		"github.com": "your-token-here"
	},
	"gitlab-token":{
		"git1.yourdomain.com": "your-token-here"
	}
}

```

Also list private GitLab domains in the build variant's `composer_json`:

```
{
	"config": {
		"gitlab-domains":[
			"git1.yourdomain.com"
		]
	}
}

```

## Composer cache errors

Each build starts with a clean Composer cache. Retrying creates a new workspace; clearing the Workbench's Composer cache does not affect the build.

If asset-packagist returns stale package information, enable `asset_packagist_cache_fix` on the build variant. It prepends cache endpoints for asset packages in the variant's last successful lock. Without a previous lock, the build uses its configured repositories.

## Publishing the archive

The build server needs `tar` on its path and a filesystem that supports hard links for the artifact directory. The pipeline uses a private staging directory and publishes the completed `.tar.gz` without replacing an existing build of the same name.