#!/usr/bin/env python3
import os

import aws_cdk as cdk

from aws_bedrock_ats_analyzer_php.aws_bedrock_ats_analyzer_php_stack import AwsBedrockAtsAnalyzerPhpStack


app = cdk.App()

# Check Stage
stage = app.node.try_get_context("stage") or "prod"

# Dynamic Stack Name
stack_id = "AwsBedrockAtsAnalyzerPhpStack"
if stage != "prod":
    stack_id = f"AwsBedrockAtsAnalyzerPhpStack-{stage}"

AwsBedrockAtsAnalyzerPhpStack(app, stack_id,
    env=cdk.Environment(
        account=os.getenv('CDK_DEFAULT_ACCOUNT'),
        region='us-west-2'
    ),
)

app.synth()
